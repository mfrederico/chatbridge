# ChatBridge

Lightweight bi-directional messaging bridge for PHP. Relay messages and files between your app and Discord, Slack, Telegram, or any platform via a simple adapter interface.

**Zero dependencies.** Pure PHP 8.1+. ~1600 lines.

## Quick Start

```bash
composer require tiknix/chatbridge
```

Or as a path dependency:

```json
{
    "repositories": [{ "type": "path", "url": "../chatbridge" }],
    "require": { "tiknix/chatbridge": "@dev" }
}
```

## How It Works

```
Your App ←→ Bridge ←→ Adapter ←→ Discord / Slack / Telegram
```

The Bridge is a thin relay. Your app stores messages however it wants. The Bridge just forwards them to an external platform (and vice versa), with dedup to prevent echo loops.

```php
use ChatBridge\Bridge;
use ChatBridge\Adapters\DiscordAdapter;

$adapter = new DiscordAdapter($botToken, $publicKey, $guildId);
$bridge  = new Bridge('ltz', $adapter, '/cache/bridges/ltz-sync.sqlite');

// Outbound: your app → Discord
$bridge->relay('general', $localMsgId, 'Hello!', 'Alice');
$bridge->relayFile('general', $localMsgId, 'photo.jpg', 'image/jpeg', $bytes, 'Check this');
$bridge->relayEdit('general', $localMsgId, 'Hello! (edited)', 'Alice');
$bridge->relayDelete('general', $localMsgId);

// Inbound: Discord webhook → your app
$result = $bridge->receive($headers, $webhookBody);
// Returns: ['type' => 'create', 'channel' => 'general', 'author' => 'Bob', 'text' => '...', 'files' => [...]]
```

## Tenant Isolation

Each Bridge instance is scoped to one tenant. Isolation is enforced at three levels:

1. **One Bridge per tenant** — constructed with a specific tenant ID and channel map
2. **One SQLite sync file per tenant** — `ltz-sync.sqlite`, `dev-sync.sqlite` — physically separate
3. **TenantScope rejects unknown channels** — inbound messages from other tenants' channels return null

Channel names are auto-prefixed: local `general` → external `ltz-general`. Or provide an explicit map:

```php
$bridge = new Bridge('ltz', $adapter, $syncDb, [
    'general'  => 'some-custom-channel-id',
    'shipping' => 'another-channel-id',
]);
```

## Adapters

### Discord

```php
use ChatBridge\Adapters\DiscordAdapter;

$adapter = new DiscordAdapter(
    botToken:  'your-bot-token',
    publicKey: 'your-app-public-key',  // for webhook verification (optional)
    guildId:   'your-server-id',       // for channel creation/lookup
);

// Pre-load channel name → ID mappings
$adapter->loadChannels();
```

**Setup:**

1. Create a Discord application at https://discord.com/developers/applications
2. Go to **Bot** tab → "Reset Token" → copy the token
3. Enable **Message Content Intent** under Bot → Privileged Gateway Intents
4. Go to **OAuth2 → URL Generator**:
   - Scopes: `bot`
   - Permissions: Send Messages, Read Messages/View Channels, Attach Files, Manage Messages
5. Open the generated URL → select your server → Authorize
6. Get your Guild (Server) ID: Discord Settings → Advanced → Developer Mode → right-click server → Copy Server ID
7. Create channels matching the naming convention: `{tenant}-general`, `{tenant}-shipping`, etc.

### Slack

```php
use ChatBridge\Adapters\SlackAdapter;

$adapter = new SlackAdapter(
    botToken:      'xoxb-your-bot-token',
    signingSecret: 'your-signing-secret',  // for webhook verification (optional)
);

$adapter->loadChannels();

// Handle Slack's URL verification challenge in your webhook endpoint:
$challenge = $adapter->getChallenge($requestBody);
if ($challenge) { echo $challenge; exit; }
```

**Setup:**

1. Create a Slack app at https://api.slack.com/apps
2. **Bot Token Scopes** (OAuth & Permissions): `chat:write`, `files:read`, `files:write`, `channels:read`, `channels:manage`
3. **Event Subscriptions**: Enable, set Request URL to your webhook endpoint, subscribe to `message.channels`
4. Install to workspace, copy the Bot User OAuth Token

### Telegram

```php
use ChatBridge\Adapters\TelegramAdapter;

$adapter = new TelegramAdapter(
    botToken:    'your-bot-token',
    secretToken: 'your-webhook-secret',  // optional, set via setWebhook
);

// Telegram requires manual channel mapping (no auto-discovery via Bot API)
$adapter->mapChannel('general', '-100123456789');
$adapter->mapChannel('shipping', '-100987654321');
```

**Setup:**

1. Create a bot via [@BotFather](https://t.me/BotFather) → copy the token
2. Set webhook: `https://api.telegram.org/bot{TOKEN}/setWebhook?url={YOUR_URL}&secret_token={SECRET}`
3. Create groups manually, add the bot, then get chat IDs and map them

### Custom Adapter

Implement `ChatBridge\Contracts\PlatformAdapter`:

```php
use ChatBridge\Contracts\PlatformAdapter;
use ChatBridge\Contracts\InboundEvent;

class MyAdapter implements PlatformAdapter
{
    public function send(string $channel, string $text): string { /* return external msg ID */ }
    public function sendFile(string $channel, string $filename, string $mime, string $data, string $text = ''): string { }
    public function edit(string $channel, string $externalMsgId, string $text): bool { }
    public function delete(string $channel, string $externalMsgId): bool { }
    public function parse(array $headers, string $body): ?InboundEvent { }
    public function verify(array $headers, string $body): bool { }
    public function createChannel(string $name): string { }
}
```

## Inbound Webhooks

Your app needs to expose a webhook endpoint for each platform. The Bridge handles parsing and verification:

```php
// POST /api/bridge/webhook
$body    = file_get_contents('php://input');
$headers = getallheaders();
$result  = $bridge->receive($headers, $body);

if ($result) {
    match ($result['type']) {
        'create' => $myStore->createMessage($result['channel'], $result['author'], $result['text']),
        'edit'   => $myStore->editMessage($result['local_id'], $result['text']),
        'delete' => $myStore->deleteMessage($result['local_id']),
    };

    // For new messages, confirm so edit/delete sync works later
    if ($result['type'] === 'create') {
        $bridge->confirmReceived($result['external_id'], $newLocalId);
    }
}
```

### Inbound result shapes

**Create:**
```php
['type' => 'create', 'channel' => 'general', 'author' => 'Bob', 'author_id' => '12345',
 'text' => 'Hello', 'files' => [InboundFile, ...], 'external_id' => '...']
```

**Edit:**
```php
['type' => 'edit', 'channel' => 'general', 'local_id' => '42', 'text' => 'Updated text']
```

**Delete:**
```php
['type' => 'delete', 'local_id' => '42']
```

### File handling for inbound messages

Files arrive as `InboundFile` objects with a URL (or file ID for Telegram). Download them using the adapter:

```php
foreach ($result['files'] as $file) {
    // Discord/Slack: $file->url is a CDN URL
    $downloaded = $adapter->downloadFile($file->url);
    // $downloaded = ['data' => ..., 'mime' => ..., 'filename' => ...]

    $myStore->saveAttachment($localMsgId, $downloaded['filename'], $downloaded['data']);
}
```

## Echo Loop Prevention

The `SyncMap` (SQLite) tracks every message pair:

```
local_id=42 ↔ external_id=98765
```

- Outbound: if `local_id` exists in the map, skip (already sent)
- Inbound: if `external_id` exists in the map, skip (it's our own echo)

This is automatic — you don't need to manage it.

## Test Client

A browser-based test UI is included for development:

```bash
cd chatbridge
php -S localhost:8899 -t test/ test/router.php
# Open http://localhost:8899
```

Two side-by-side chat panels (Local App vs External Platform) with an event log in the middle. Send from either side and watch messages bridge across.

### Mock mode (default)

Works out of the box — no external accounts needed. Messages relay through a mock adapter backed by SQLite.

### Live mode

Copy `test/config.example.ini` to `test/config.ini` and fill in your credentials:

```ini
[bridge]
tenant = demo
adapter = discord

[discord]
bot_token = "your-bot-token"
guild_id = "your-server-id"
```

Supported adapters: `mock`, `discord`, `slack`, `telegram`.

In live mode, the local panel sends real messages to your Discord/Slack/Telegram channels. The external panel shows a note to check your real channel instead.

For inbound (external → local) in live mode, you need to set up webhooks pointing to `/api/webhook` on your test server, or run a gateway bot process.

## How To: Discord (Step by Step)

Complete walkthrough to get ChatBridge talking to Discord.

### 1. Create a Discord Server

Skip this if you already have one. Open https://discord.com/app in your browser (no install needed), click the **+** button in the left sidebar, and create a server.

### 2. Create Channels

In your Discord server, create text channels matching the `{tenant}-{channel}` pattern. For example, if your tenant is `demo`:

- `#demo-general`
- `#demo-shipping`
- `#demo-assembly`

Right-click your **server name** (top of channel list) → **Copy Server ID** and save it. This is your **Guild ID**.

> If you don't see "Copy Server ID", enable Developer Mode first: User Settings (gear icon) → App Settings → Advanced → Developer Mode → On.

### 3. Create a Discord Bot

1. Go to https://discord.com/developers/applications
2. Click **"New Application"** → name it (e.g., `ChatBridge`) → Create
3. Go to **Bot** (left sidebar):
   - Click **"Reset Token"** → **copy the token** and save it somewhere safe (you can't see it again)
   - Scroll down to **Privileged Gateway Intents**
   - Enable **Message Content Intent** (required to read message text)
   - Click **Save Changes**

### 4. Invite the Bot to Your Server

1. Still in the Discord Developer Portal, go to **OAuth2 → URL Generator** (left sidebar)
2. Under **Scopes**, check: `bot`
3. Under **Bot Permissions**, check:
   - Send Messages
   - Read Messages/View Channels
   - Attach Files
   - Manage Messages (for edit/delete sync)
4. Copy the **Generated URL** at the bottom
5. Open it in a new browser tab → select your server → **Authorize**

You should see the bot appear in your server's member list (it will be offline until you run the gateway).

### 5. Create config.ini

```bash
cd ~/development/chatbridge
cp test/config.example.ini test/config.ini
```

Edit `test/config.ini`:

```ini
[bridge]
tenant = demo
adapter = discord

[bot]
webhook_url = "http://localhost:8899/api/webhook"

[discord]
bot_token = "paste-your-bot-token-here"
public_key = ""
guild_id = "paste-your-guild-id-here"
```

### 6. Run It

You need two terminals:

**Terminal 1** — Test server (serves the web UI + API):
```bash
cd ~/development/chatbridge
php -S localhost:8899 -t test/ test/router.php
```

**Terminal 2** — Discord gateway bot (listens for Discord messages):
```bash
cd ~/development/chatbridge
php test/discord-bot.php
```

You should see output like:
```
╔══════════════════════════════════════════════╗
║  ChatBridge Discord Gateway Bot              ║
╠══════════════════════════════════════════════╣
║  Guild: 1234567890123456789                  ║
║  Webhook: http://localhost:8899/api/webhook  ║
╚══════════════════════════════════════════════╝

[*] Fetching gateway URL...
[+] Gateway: wss://gateway.discord.gg/?v=10&encoding=json
[+] Bot user: ChatBridge#0 (ID: 9876543210)
[+] Connected to gateway
[+] Heartbeat interval: 41250ms
[+] Identify sent
[+] READY — session: abc123
[*] Listening for messages...
```

### 7. Open the Test Client

Open http://localhost:8899 in your browser. You now have:

- **Left panel (Local App)** — type here, messages relay to Discord
- **Right panel (External)** — in live mode, check your Discord channel directly
- **Event log** — shows bridge relay activity

### 8. Test It

1. **Local → Discord**: Type a message in the left panel → it appears in your Discord `#demo-general` channel
2. **Discord → Local**: Type a message in Discord's `#demo-general` → the gateway bot picks it up → it appears in the left panel
3. **Files**: Paste a screenshot (Ctrl+V / Cmd+V) in either panel, or use the paperclip button

### Troubleshooting

| Problem | Fix |
|---------|-----|
| Bot token error | Make sure you copied the full token, no extra spaces |
| "Cannot resolve Discord channel" | Your channels must match the `{tenant}-{channel}` pattern (e.g., `demo-general`) |
| Messages not arriving from Discord | Check that **Message Content Intent** is enabled in the Bot settings |
| Gateway bot disconnects | It auto-reconnects. If it keeps dying, check your token is valid |
| Bot is offline in Discord | The bot only shows online while `discord-bot.php` is running |
| "403 Missing Permissions" | Re-invite the bot with the correct permissions (step 4) |

## Project Structure

```
chatbridge/
├── composer.json
├── src/
│   ├── Bridge.php                  # The relay (~240 lines)
│   ├── SyncMap.php                 # Dedup log, SQLite
│   ├── TenantScope.php             # Channel mapping + tenant guard
│   ├── Contracts/
│   │   ├── PlatformAdapter.php     # Interface all adapters implement
│   │   ├── InboundEvent.php        # Inbound message DTO
│   │   └── InboundFile.php         # Inbound file DTO
│   └── Adapters/
│       ├── DiscordAdapter.php      # Discord Bot API
│       ├── SlackAdapter.php        # Slack Web API + Events API
│       ├── TelegramAdapter.php     # Telegram Bot API
│       └── MockAdapter.php         # For testing
└── test/
    ├── index.html                  # Browser test UI
    ├── api.php                     # Test API backend
    ├── router.php                  # PHP built-in server router
    └── config.example.ini          # Configuration template
```

## License

MIT
