# di_bot

PHP 8.3 transport for Telegram, MAX and Instagram. No database, environment lookup, or CMS dependency.

Releases are git tags (`0.1.0`, `0.2.0`, …); changes and upgrade notes are in the GitHub
release notes. Applications pin a released version, for example `"dimaninc/di_bot": "^0.2"`.

## Send a message

```php
use diBot\{Button,Config,Keyboard,Platform};

$api = Platform::Telegram->api(new Config(token: $token));
$response = $api->sendMessage('12345', 'Choose an answer', new Keyboard([
    [Button::callback('Yes', 'answer:1')],
    [Button::link('Website', 'https://example.com')],
]));
```

The application supplies secrets. A custom Telegram `baseUrl` requires `proxySecret`;
requests to the standard API omit the proxy header. API requests never follow redirects.
Message text is plain text; the application splits texts that exceed adapter limits.
`setCommands()` accepts `[['command' => 'help', 'description' => 'Help']]` on both
platforms (up to 32 entries, names of 1–32 lowercase ASCII letters/digits/underscores
starting with a letter, descriptions of 1–128 UTF-16 units); an empty list removes the menu.
Invalid payloads and limits raise exceptions rather than silently changing callback data
or dropping buttons. Optional `Button::marked()` decoration tolerates cosmetic failures.

## Ask for a phone number

```php
$cancel = Button::text('Cancel')->marked('negative');
$api->sendMessage($chatId, 'Share your number', new Keyboard([
    [Button::contact('Share number')],
    [$cancel],
]));

// Later, on the incoming update (compare with the final label: marked() adds an icon):
if ($update->text === $cancel->text) {
    // The text button sends its label as an ordinary message.
    $api->sendMessage($chatId, 'Cancelled', Keyboard::removeReply());
} elseif ($update->contact !== null) {
    if ($api->isOwnContact($update)) {
        $phone = $update->contact->phone; // as sent, normalize in the app
        $api->sendMessage($chatId, 'Thanks', Keyboard::removeReply());
    } else {
        // A forwarded or address-book card: ask for the user's own number.
    }
}
```

MAX renders `Button::contact()` as an inline `request_contact` button (at most three
buttons in its row) and `Button::text()` as an inline `message` button. Telegram supports
both only in the keyboard under the input field, so there such a keyboard may hold contact
and text buttons only (mixing with callback or link buttons raises an exception), and it
cannot be attached to an edit; `Keyboard::removeReply()` removes it with the next message
(`one_time_keyboard` only collapses it). Elsewhere `removeReply()` is just an empty keyboard:
MAX inline buttons on the earlier message stay pressable until that message is edited
without a keyboard (`editMessage()`). Instagram has neither button. Telegram allows the
contact button in private chats only. A text button's label is its payload: an empty,
padded or over-limit label raises an exception instead of being truncated.

`isOwnContact()` is true only when the platform confirms the number belongs to the sender:
Telegram – `contact.user_id` (set by Telegram from the number) equals the sender; MAX – the
attachment `hash` matches HMAC-SHA256 of `vcf_info` keyed with the bot token (a card shared
via the paperclip or the address book has no `hash`) and `max_info.user_id`, when present,
equals the sender. `contact->phone` keeps the platform's format: Telegram may omit `+`,
MAX sends the vCard `TEL` value. Phone numbers are personal data: do not log them.

`Platform::Max` uses raw `Authorization` and the bundled CA only for
`platform-api2.max.ru`. Uploads to public HTTPS storage carry no API credentials or custom
CA. The cURL client rejects private/special IPs, pins DNS, disables proxies for uploads
and public downloads, and caps API response bodies at 8 MiB. `Http\Client` is injectable for tests.

## Media

```php
use diBot\Outgoing\{Media,Sender};

$text = 'Your result';
$result = (new Sender($api))->send('12345', $text, fn() => new Media(
    kind: 'document', mime: 'application/pdf', size: filesize($path), localPath: $path
), fallbackText: $text . "\n\nDownload: https://example.com/result.pdf");
```

`Policy` decides once, then `Sender` calls the transport. A definitive media refusal
falls back to text once; failure of the fallback propagates. Network errors, invalid
JSON and HTTP 5xx have an uncertain delivery outcome: `Sender` rethrows without sending
fallback text, even if the failure happened before the final send. This conservative
rule avoids duplicate messages when a successful send loses its response.
Rate limits and `MediaNotReadyException` also propagate without text fallback.
`send(..., fallbackWhenBlocked: false)` rethrows blocked-chat errors instead of trying
text in the same chat; the default is `true` to allow text when media permissions differ.
Use `false` for deliveries where a second request is unwanted. A media 403 alone must
not be treated as proof that a user stopped the bot, especially in groups.
Set `mediaEnabled: false` on `Sender`
to skip the media factory. Photo and document are supported. `sendFileId()` reuses a
Telegram file ID or a MAX token; storing these identifiers belongs to the application.

Both adapters use a conservative **7 MiB** upload budget, compatible with an 8 MiB
Telegram proxy buffer. This is a library limit, not MAX's native upload ceiling.
Local files are preferred and their actual size is checked before upload. MAX photos
up to 5 MiB may instead use a supplied public URL. Telegram uses local uploads because
it may not reach the application's public host. A `caption_too_long` decision skips
media and sends the original `$text` with its keyboard, ignoring `$fallbackText`.
This preserves the main text when only the caption limit is exceeded. The text must
still fit `TEXT_MAX_UNITS`; otherwise sending fails without replacing it with a shorter
fallback. Splitting longer text or sending media and text separately belongs to the app.
For other fallback paths, `$fallbackText` replaces `$text` completely: include all text
that must reach the user, as in the example above.

MAX `attachment.not.ready` retries use 2/4/8 second delays only when
`Config(retryMediaInCli: true)` is explicitly set and `PHP_SAPI === 'cli'`.
There are no automatic retries for ambiguous delivery errors or ordinary sends.
When an uploaded MAX file is still processing, `MediaNotReadyException` exposes its
`kind` and `getFileId()` after the retry budget (immediately when retries are disabled).
`Sender` preserves that exception. Catch it **inside your update handler**, persist the
file ID and schedule `sendFileId()` later without uploading again. Queueing and durable
storage belong to the application. A photo sent by URL has no reusable upload token;
its `attachment.not.ready` remains a plain `ApiException` and can fall back to text.
Never log the file ID or signed download URLs.

`editMessage(..., keyboard: null)` and an empty `Keyboard` remove existing buttons.
MAX reads the current message before every edit. Without `isCaption: true`, any
non-keyboard attachment causes `ApiException(reason: 'caption_required')` before PUT.
Thus accidentally editing a media message as text cannot remove its media. A missing
or malformed message/attachment list also aborts the edit.
Use `isCaption: true` for messages with media: MAX retains photo/document tokens, then
replaces the buttons; Telegram edits the caption. GET and PUT are separate requests;
the application should serialize edits to the same message.
MAX response-only fields (`photo_id`, `url`) are not echoed into the edit request.
Malformed attachments, missing tokens and unsupported media abort before PUT so an
edit cannot silently delete them. With no media,
MAX removes buttons using `attachments: []`, not an empty keyboard attachment.

## Incoming attachments

`AbstractUpdate::attachments` contains photo/document `Attachment` objects with
`kind`, `ref`, `url`, `mime`, `size` and `filename`. `kind` is how the user sent it:
`photo` only for a Telegram `photo` or a MAX `image`; a file is `document` even when it is
an image (a HEIC or TIFF sent as a file is not shown as a photo). Telegram selects the
largest photo variant; MAX preserves the temporary CDN URL. Callback updates never expose
the old message's attachments as new uploads. Names, MIME and reported sizes in updates
are untrusted metadata; `KindResolver` provides descriptive labels by MIME or extension
when an application wants one. It is not a send kind: do not pass its result to
`sendFileId()` or `Media::kind` (a file labelled `photo` would go as a photo and fail).

```php
use diBot\Exception\DownloadException;

foreach ($update->attachments as $attachment) {
    try {
        $file = $api->downloadAttachment($attachment->ref, $attachment->url);
        // $file->bytes and $file->mime; storage and content validation belong to the app.
    } catch (DownloadException $e) {
        // $e->permanent: retrying this source is pointless.
        // $e->rateLimitDelay(): earliest retry in seconds, or zero.
    }
}
```

Telegram obtains a fresh `file_path` with `getFile`, then fetches `/file/bot…/…` from
the configured API base. A proxy must support that path as well as API calls. Secret
headers never follow redirects. MAX downloads require a CDN URL: the reference alone
cannot renew an expired URL. Public downloads allow at most three absolute HTTPS
redirects; each hop is checked and DNS-pinned by `CurlClient`. No API credentials or
custom CA bundle are sent to a CDN.

`Config(maxDownloadBytes: 5 * 1024 * 1024, downloadTimeout: 30)` sets the default byte
cap and timeout per request. The byte cap is configurable up to 20 MiB. cURL aborts
while reading an oversized body, regardless of metadata or Content-Length. Files are
returned in memory; the library does not write them to disk or update database rows.
Expired MAX URLs (403/404/410), invalid URLs and oversized bodies are permanent download
errors. Network errors, empty responses, partial responses and HTTP 5xx are retryable;
a caller should bound retries. `Download::mime` is the HTTP Content-Type, not a guarantee
that bytes are safe to serve inline. A 3xx without a usable Location, including 304,
is a temporary `invalid_redirect`, not a permanently blocked URL. TLS configuration
failures are permanent until configuration is corrected. Telegram configuration errors
raised during `getFile` are wrapped in `DownloadException` (`invalid_configuration`).

## Blocked chats and rate limits

MAX `chat.denied`, `chat.blocked`, `bot.blocked` and `user.blocked` set `ApiException::blocked`.
Free-form MAX error text and arbitrary codes containing `block` do not. Telegram 403
sets this flag for forbidden chats, including blocked/deactivated users; it is a delivery
restriction, not proof of a particular user action. `chat.denied` is an empirical code;
the other three MAX codes are compatibility assumptions without live confirmation.
These codes and `too.many.requests` are not guaranteed by the published MAX reference.
Unit fixtures verify classification only; HTTP 429 remains the documented rate-limit
signal independently of the string code. An unknown code is an ordinary API error.

`$api->rateLimitDelay($response, $httpStatus)` classifies raw platform responses;
callers using the API normally read `$exception->rateLimitDelay()`. Telegram's
`parameters.retry_after` and numeric `Retry-After` headers are preserved. HTTP 429 and
MAX `too.many.requests` use a one-second minimum when no valid delay is supplied.
Send operations and downloads never sleep or retry automatically on rate limits:
workers should reschedule after that delay. `Sender` does not immediately try text.
MAX `answerCallback($id)` with an empty notification is a successful no-op (`['ok'=>true]`);
a nonempty notification still calls `/answers`. The no-op is a local result, not an
acknowledgement from MAX. Its effect on client loading indicators needs live acceptance.
The reference describes notifications but currently omits the `notification` field from
its request schema; the SDK exposes it. Validate both paths on supported MAX clients.

## Updates and webhooks

`Telegram\Update::fromArray()` and `Max\Update::fromArray()` return a shared update
or `null` for unsupported data. IDs are strings, commands include `/start` payload and
an optional `commandTarget` from `/command@BotName`. The application filters addressed
commands, group chats, and duplicate events. MAX deduplication IDs use message/callback
identity, not a timestamp alone. `bot_started` maps to `start`; a missing/invalid
timestamp makes that event malformed
and it is ignored, rather than assigning all starts the same deduplication ID.
MAX has no documented locale in User: `userProfile['language']` is empty when absent.
Do not assume TamTam's `user_locale` field exists in MAX or overwrite a known language
with this empty value.

`membership` marks an update that only reports the bot's presence in a **private chat**:
`AbstractUpdate::MEMBERSHIP_STOPPED` (`'stopped'`) – the user stopped (blocked) the bot,
`MEMBERSHIP_STARTED` (`'started'`) – the user returned it; `''` for every other update.
Such an update has `chatId`, `userId`, `isPrivateChat` and `userProfile`, but no
`messageId`, text, command, attachments or callback, so a handler can record it and skip
replying: replying to a user who has just stopped the bot fails. Group and channel events
(the bot added or removed by a member) are not reported: MAX has no such events in the
subscription, and the field would mean different things on the two platforms.

The platforms differ in how a return looks:

- Telegram sends `started` as a separate event (unblocking); a `/start` after it is
  another, ordinary update. A first contact has no `started` event at all.
- MAX `bot_started` means "first contact or return after a stop" (MAX reference) and is
  the `/start` command with its payload, so it has `membership = ''`: a handler that skips
  membership updates still handles every `/start`. MAX never yields `started`.

Details per platform:

- Telegram `my_chat_member` in a private chat: the event is a change of presence, not of
  status. `old_chat_member` and `new_chat_member` are compared (present: `member`,
  `administrator`, `creator`, `restricted` with `is_member: true`); appearing gives
  `started`, disappearing (`kicked`, `left`) gives `stopped`, anything else is ignored
  (`null`), as are events without both statuses.
- MAX `bot_stopped` (present in the MAX reference: the user stopped or deleted the bot;
  deleting also sends `dialog_removed`, which is not subscribed) maps to `stopped`. It and
  `bot_started` require a valid timestamp; their deduplication IDs include the event
  type, so a start and a stop with the same chat, user and timestamp never collide. The
  `bot_stopped` fields (`chat_id`, `user`, `timestamp`) mirror `bot_started`; the reference
  page does not list them statically and they are not confirmed live.

Treat any ordinary update from the user as presence too.

`raw` holds the source update as decoded JSON (`json_decode(..., true)`), from a webhook
body or a polling batch alike, so an application that stores updates does not need the raw
response. It is not byte-exact: an empty object `{}` re-encodes as `[]`; parsing the
re-encoded value with `fromArray()` gives an equal update. Only updates the library hands to
the application carry it: items `fromArray()` rejects (unsupported types, group membership
events, malformed ones) are dropped from a polling batch and cannot be stored. It contains
user data and file URLs: do not log it.

`otherContent` lists kinds of message content the library does not expose as
`attachments`, in order of appearance and without duplicates: `voice`, `audio`, `video`,
`video_note`, `sticker`, `animation`, `location`, `contact`, `poll`, `other`. It holds
kinds only, never file references or URLs, and is empty for callbacks. Use it to record
"voice message, cannot be played" instead of an empty message.

- Telegram: `voice`, `audio`, `video`, `video_note`, `sticker`, `animation`, `location`,
  `venue` (as `location`), `contact`, `poll`, `dice` (as `other`). An animation also
  carries `document`; it stays out of `attachments` and is reported once as `animation`.
  Content without a kind of its own – `story`, `game`, `paid_media`, `invoice`,
  `giveaway`, `giveaway_winners`, `checklist` – is `other`. The list is explicit: service
  fields (`new_chat_members`, `pinned_message` and the like) are not content.
- MAX: attachment types other than `image`, `file` and `inline_keyboard`; `audio`,
  `video`, `sticker`, `location`, `contact` keep their names, `share` and unknown types
  become `other`, as do `image` and `file` without a token and URL (nothing to download).
  Malformed elements (not an object, no string `type`) are skipped: they are not something
  the user sent.
  The MAX reference has no separate voice type; voice messages are
  expected to arrive as `audio`, which is not confirmed live. MAX never yields `voice`,
  `video_note`, `animation` or `poll`.

Extend `AbstractController` and implement `handle(AbstractUpdate $update): void`.
Call `emitWebhook($rawBody, $suppliedSecret)` to emit HTTP 200 and `{"ok":true}`.
Use `webhook()` instead when your framework owns the HTTP response. The application
extracts Telegram's `X-Telegram-Bot-Api-Secret-Token` or MAX's
`X-Max-Bot-Api-Secret` header and passes its value as `$suppliedSecret`.
`setWebhook()` requires `Config::webhookSecret`: Telegram accepts 1–256 and MAX 5–256
ASCII letters, digits, underscores or hyphens. MAX sends it as `secret` in the subscription
body. Do not embed the secret in the endpoint URL.

Subscribed update types live in one constant per platform, used by both `setWebhook()`
and `getUpdates()`: `Telegram\BotApi::UPDATE_TYPES` (`message`, `callback_query`,
`my_chat_member`) and `Max\BotApi::UPDATE_TYPES` (`message_created`,
`message_callback`, `bot_started`, `bot_stopped`). Existing webhooks keep their old list
until `setWebhook()` is called again. `Config(webhookMaxConnections: 1)` makes Telegram
deliver updates of a bot one at a time, so two updates of one chat cannot be reordered by
parallel connections; the price is that one slow update delays every chat of the bot (and a
response slower than Telegram's timeout is retried). Without it Telegram's default (40)
applies.

MAX `setWebhook()` sends POST for the requested URL; it does not itself delete
other subscriptions. Automatic replacement is not assumed. `deleteWebhook($url)` validates
the URL as `setWebhook()` does, reads GET `/subscriptions` and removes only that
subscription with one DELETE `/subscriptions?url=…` (a duplicate entry does not add a
request); if it is not there, nothing
happens, as on Telegram, so a repeated disconnect is not an error. Use it to disconnect one
bot without touching subscriptions of other services. `deleteWebhook()` without an
argument removes all current subscriptions: one GET plus one DELETE per subscription. When
intentionally replacing all endpoints, call it before `setWebhook($newUrl)`; this creates
a delivery gap if registration fails. Verify subscriptions via GET `/subscriptions` after
changing the URL. Telegram has exactly one
webhook per bot: with `$url` it first reads `getWebhookInfo` and removes the webhook only
if it is exactly that URL (strict comparison), so a webhook of another service the bot was
handed to stays (two requests); without `$url` it removes any webhook. On both platforms
the check and the removal are two requests, not atomic: a webhook another service sets
between them can be removed too. Custom `AbstractBotApi` subclasses must declare
`deleteWebhook(?string $url = null): void`.
Empty token or webhook secret disables processing. Comparison uses `hash_equals`.
Malformed JSON, handler exceptions, and logger failures still acknowledge the webhook.

The hosting entry point must also guard failures **before the controller is constructed**,
including environment parsing and database bootstrap. The package cannot intercept them.
No raw payload values, tokens, API error descriptions, or exception messages are logged.
`ApiException` exposes HTTP status, a bounded reason and a conservative blocked flag;
its message contains no third-party response text. Known HTTP-client reasons survive
`exchange()`: `tls_untrusted_ca` (cURL 60), `tls_ca_file` (77),
`tls_client_certificate` (58), `response_too_large`, `curl_init`, `network_error`.
Unknown client exceptions/reasons are scrubbed to `network_error`, with no previous
exception. Logs include the safe reason and HTTP status; TLS setup failures are not
retried by polling.

## Polling

Implement `CursorStore` outside the package. `load()` returns a string cursor or `null`
for an explicitly initialized new store; absent, unreadable and corrupt stores must
throw. `save()` must throw on failure. Hold a lock for the entire poller lifetime.

`poll($store, maxBatches: 0)` validates and tests the store before removing webhooks.
It saves the platform cursor after attempting every update in the batch. Handler
exceptions are logged without message text and skipped, matching the webhook policy;
later updates continue. Persist any required retries inside the handler before returning. A crash
before checkpointing may redeliver events: the application still needs deduplication.
Telegram advances to `max(valid update_id) + 1`; MAX uses the response `marker` unchanged.
Malformed Telegram IDs are logged without payload and skipped when valid IDs allow
progress. A malformed batch with no advancing valid ID fails with `invalid_update_id`:
there is no safe offset to infer; repair the upstream response before restarting.
Malformed MAX entries are skipped using the independently supplied marker.
An empty MAX batch may omit `marker` or return null: the stored cursor stays unchanged.
A nonempty batch without a marker fails rather than silently losing position.
Store errors stop the loop. Network errors, HTTP 5xx, invalid JSON and rate limits in
`getUpdates()` receive at most three retries per batch: 1/2/4 seconds for uncertain
responses, or the platform delay for rate limits. Retries reuse the same cursor and do not consume `maxBatches`. After
the budget is exhausted the exception propagates with the cursor unchanged. API
rejections and setup errors (webhook removal, initial prompt) are not retried. An optional `shouldContinue` closure and finite
`maxBatches` allow graceful termination. Override `pollingStarted()` to send a test prompt
once polling has removed webhooks. Use a separate test bot: polling removes its webhooks.

MAX documents polling as a development/testing interface; use webhooks for production.

## Application integration

Handle `MediaNotReadyException` and rate-limit
exceptions where media is sent; they no longer trigger an immediate text fallback.
Polling now skips handler failures, and custom `AbstractBotApi` subclasses must implement
`downloadAttachment()` and `rateLimitDelay()`. Custom HTTP clients should honor
`Request::maxResponseBytes` and the public-download guard and return lowercase keys
in `Response::headers`. Outgoing video and button intents remain unsupported.

## Limits and compatibility

Adapter constants describe enforced limits. Labels are cut at UTF-16 boundaries.
The 64-unit label cap is a library UX policy; Telegram does not document that cap.
MAX link rows are split at 3 buttons, callback-only rows at 7; keyboards have at most
30 rows and 210 buttons. Telegram uses 8 per row and 100 total as a conservative policy.
The caller must paginate when the total limit is exceeded.

No business logic or storage implementation is included. `setWebhook()` does not choose a production URL: that is
the application's responsibility.

## Instagram

`Platform::Instagram` uses the Instagram API with Facebook Login for Business
(`graph.facebook.com`, Graph API `Instagram\BotApi::GRAPH_VERSION`, now `v26.0`).
`Config::token` is the Business Integration System User (BISU) token from `Instagram\Auth`,
sent only as `Authorization: Bearer`, never in the URL. `Config::accountId` is the
Instagram account ID (`17841…`, from `Auth::accounts()`), numeric. Account calls
(`getMe()`, messages, media, subscriptions) go to `/{accountId}/…` and fail without it –
with this token `/me` is the system user, not the account. Comment, reply and profile calls
are addressed by their own IDs.
A custom `baseUrl` (a Worker proxy) requires `proxySecret`, sent as `X-Proxy-Auth`, as for
Telegram. The bot never writes first: a message is allowed within 24 hours of the user's
last message, or as one private reply to a comment.

```php
$config = new Config($bisuToken, accountId: $igAccountId);
$api = Platform::Instagram->api($config);
```

The account owner must turn on "Allow access to messages" in the Instagram app settings.
Without it every send fails with `messaging_disabled`.

**Breaking changes in 0.5.0.** Instagram Login (`graph.instagram.com`, long-lived user
tokens) is removed without a compatibility layer. `Auth` takes a `configId` and has no
`longLived()`/`refresh()`; `authorizeUrl()` takes no scopes; `Token` has only
`accessToken` and `expiresIn`; `Config::accountId` is required for Instagram; `getMe()`
no longer returns `app_scoped_id`. Accounts connected through Instagram Login must log in
again. A proxy must now forward everything, including `/v26.0/oauth/access_token`, to
`graph.facebook.com`: update it before the library. Any `baseUrl` other than
`graph.facebook.com` is treated as a proxy, so an old explicit `https://graph.instagram.com`
fails with "Instagram proxy requires a secret". `setWebhook()` no longer subscribes
`live_comments`: live video comments stop arriving after the next `setWebhook()`.

### Webhook, events and routing

The webhook URL is one per Meta app and is set in the Meta dashboard, not per bot.
`Instagram\Webhook` replaces `AbstractController`: its `webhook()` throws `LogicException`, and
`poll()` throws `unsupported` before touching the store or the subscription.

```php
use diBot\Instagram\Webhook;
use diBot\Exception\SignatureException;

$webhook = new Webhook($appSecret, $verifyToken);
// GET: PHP's $_GET (hub_mode, …) and raw names (hub.mode) both work.
$challenge = $webhook->challenge($_GET); // echo as text/plain; null → 403
// POST: verify X-Hub-Signature-256, store one row per event, answer 200.
try {
    $signature = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '';
    foreach ($webhook->events($rawBody, $signature) as $event) {
        $store->save($event['entry_id'], json_encode($event));
    }
    http_response_code(200);
} catch (SignatureException | \LengthException $e) {
    // not from Meta or too large: store nothing, still answer 200 – but log it: a wrong
    // app secret makes every event fail here, and the log is the only trace
    $logger->warning('Instagram webhook rejected', ['reason' => $e::class]);
    http_response_code(200);
}
// Only a failure to store (e.g. the DB is down) may answer 5xx, so that Meta redelivers.
```

`events()` rejects bodies over 5 MiB (`LengthException`; Meta batches several updates
into one body) and a missing or wrong signature (`SignatureException`); invalid JSON or a
non-`instagram` object gives `[]`. Answer **200** in all these cases, never 5xx: Meta
retries the same body for up to 36 hours and it will fail the same way every time.
Each event is self-contained: `object`, `entry_id` (the business account that received
it), `time`, and either `messaging` (one item of `entry[].messaging`) or `change` (one
item of `entry[].changes`). The worker selects the bot by `entry_id`, then calls
`Platform::Instagram->parse($event)` (an `Instagram\Update` or `null`). Meta retries
deliveries for up to 36 hours: deduplicate by `updateId`.

`Instagram\Update` adds `accountId` (= `entry_id`) and `comment` (`Instagram\Comment` for
comment events). `chatId` and `userId` are the user's IGSID; `isPrivateChat` is `true`
for DM events and `false` for comments. There are no commands: `/start` stays plain text.
`AbstractController::webhook()` throws `LogicException` for Instagram: use `Webhook`.

Branch on `$update->comment !== null` first. A comment also has `chatId` = the commenter,
but it is **not** a DM: `sendMessage($chatId, …)` is not
allowed, the only DM path is `sendPrivateReply($update->comment->id, …)` (or a public
`replyToComment()`).

| Event | Fields | `updateId` |
|---|---|---|
| DM text | `text`, `messageId` | `message:<mid>` |
| quick reply | `text` (button title), `payload`, `callbackId` = mid – a callback like a postback | `message:<mid>` |
| postback (template button) | `text` (button title), `payload`, `callbackId` = postback mid | `postback:<mid>` |
| image / PDF | `attachments` with the CDN `url`, empty `ref` | `message:<mid>` |
| `comments` / `live_comments` | `text`, `comment`, `userProfile['username']` | `comment:<id>` |

Audio and video are reported in `otherContent`; shared posts, reels, stories and other
types as `other`. Echoes, read receipts, reactions, edits, deletions, referrals and events
from the business account itself (including its own replies under a post) give `null`.
Own comments are recognized by `from.id == entry.id`, which is not yet confirmed live:
also skip comments whose `comment->fromUsername` equals `getMe()['username']`.
Webhook comments carry no timestamp: `comment->timestamp` is the event `time` as sent
(seconds or milliseconds – not confirmed yet, see ACCEPTANCE).
Attachment URLs are signed CDN links: download them promptly with
`downloadAttachment('', $url)` (public download guard, no credentials).

### Accounts and OAuth

`getMe()` sends GET `/{accountId}?fields=id,username` and returns
`['account_id' => …, 'username' => …]` as Meta returns them (not compared with
`Config::accountId`); `account_id` is expected to equal the webhook `entry_id` (not yet
verified live, see ACCEPTANCE). `setWebhook($url)` ignores
`$url` and subscribes the account to `UPDATE_TYPES` (`comments`, `messages`,
`messaging_postbacks` – the set verified live; `live_comments` is not subscribed, since on
Standard Access it may fail the whole subscription, but such events are parsed if they
arrive) with POST `/{accountId}/subscribed_apps`; `deleteWebhook()` sends DELETE
`/{accountId}/subscribed_apps`. Unlike other platforms, `deleteWebhook($url)` ignores
`$url` and unsubscribes the whole account (the subscription is per account): never call
it from polling or dev setups that share the Meta app, or production stops receiving
events.

`Instagram\Auth` implements Facebook Login for Business ("Unified Login"). Permissions
come from a Login configuration in the Meta dashboard (`configId`), not from scopes. The
application keeps the state and stores the token encrypted:

```php
$auth = new Auth($appId, $appSecret, $configId, $redirectUri, baseUrl: $proxy, proxySecret: $secret);
$url = $auth->authorizeUrl($state);          // facebook.com/v26.0/dialog/oauth?config_id=…
$token = $auth->exchangeCode($code);         // a trailing "#_=_" is stripped
$auth->permissions($token->accessToken);     // ['instagram_basic', …] – granted only
$auth->clientBusinessId($token->accessToken); // the client's business portfolio, '' if none
foreach ($auth->accounts($token->accessToken) as $account) {
    // Instagram\Account: id (→ Config::accountId), username
}
```

The code exchange gives a BISU token: `Token` has `accessToken` and `expiresIn` (`0` – it
never expires; there is nothing to refresh). It stops working when the client removes the
integration or Meta revokes it (`invalid_token`): then a new login is needed. `var_dump`
redacts the token. Use a Login configuration that issues a never-expiring system-user
token. `expiresIn > 0` is passed through as is: either the configuration sets a token
expiry (a system-user option) or it issues a user token, where `/me` is a person. The
library refreshes neither; the application decides whether to accept such a token.

`accounts()` lists the Instagram accounts the client granted. It reads
`/me/assigned_instagram_accounts` (100 per page, at most `ACCOUNTS_MAX_PAGES` = 5 pages;
a longer list is truncated silently – more is most likely a looping cursor).
That list can be empty even when an account was granted, so the fallback is
`/{client_business_id}/owned_instagram_accounts`; it needs `business_management` in the
configuration, and a permission error on its first page (codes 10, 200–299) means "nothing
found", not a failure; on a later page it is an error. Neither path has yet returned the
granted account live (ACCEPTANCE.md). The fallback presumably lists every account the
client's portfolio owns, which may be wider than the grant, so let the client pick the
account rather than taking the first one. An empty result means "no account found", not
"the client granted nothing": without `business_management` in the configuration a granted
account may still come back empty, and a repeated login will not help. `accounts()` expects
a BISU token; with any other token `/me` lookups fail with an API error.

Meta takes the code exchange parameters, including the app secret, only in the query
string; the library never logs URLs and scrubs client errors. Grant reads send the token
as `Authorization: Bearer`. With a proxy, every call goes to `<baseUrl>/v26.0/…` with
`X-Proxy-Auth` (the proxy forwards it to `graph.facebook.com`); the proxy then sees the
app secret in the query of `/oauth/access_token`: it must not log request URLs (keep
Workers Logs and Logpush off for it).

### Sending

- Text is at most 1000 **bytes** of UTF-8 (`TEXT_MAX_BYTES`, about 500 Cyrillic letters).
  Empty text is rejected with `InvalidArgumentException` before any request
  (`sendMessage`, `sendPrivateReply`, `replyToComment`, button templates).
- Keyboards have no rows. Up to 3 buttons become a button template (callback → `postback`,
  link → `web_url`; text up to 640 characters). 4–13 callback buttons become quick
  replies. More than 3 buttons with a link, or more than 13 buttons, raise
  `InvalidArgumentException`. Titles are cut to 20 UTF-16 units; payloads are at most
  1000 bytes. The Instagram web client shows neither buttons nor templates, and quick
  replies are not shown on desktop: also parse typed answers.
- `sendPrivateReply($commentId, $text, $keyboard)` sends the one private reply allowed per
  comment (within 7 days; for live comments only during the broadcast).
  `replyToComment($commentId, $text)` posts a public reply and returns `['id' => …]`;
  its limit is the comment limit, 2200 characters (`COMMENT_MAX_CHARS`, UTF-16 units).
- `getMedia($after, $limit ≤ 100)` and `getComments($mediaId, $after, $limit ≤ 50)` return
  `Instagram\Page` (`items`, `next` cursor or `null`) of `MediaItem` (`id`, `caption`,
  `mediaType`, `permalink`, `mediaUrl`, `thumbnailUrl`, `timestamp`) and `Comment` (`id`,
  `mediaId`, `parentId`, `text`, `fromId`, `fromUsername`, `timestamp`, `live`).
  Comments are top-level only, newest first.
- `getUserProfile($igsid)` returns `UserProfile` (`id`, `username`, `name`,
  `followsBusiness`, `businessFollowsUser`, `isVerified`, `followerCount`); follow flags
  are `null` when absent. Without the user's consent (a message, a button or an ice
  breaker; a comment is not enough) it throws `consent_required`: ask the user to press a
  button, then retry.
- Media goes only by public URL; Meta downloads it. `Policy` chooses `Url` for PNG/JPEG
  photos up to 8 MiB and PDF documents up to 25 MiB with `publicUrl`; otherwise it refuses
  with `too_large`, `unsupported_type` or `no_public_url`. Media on Instagram cannot carry
  a caption or a keyboard, so `Sender` sends the media without them and then the main text
  with its keyboard as a second message; if the media is refused, it sends `fallbackText`
  as on other platforms. The text and keyboard are validated before the media goes out;
  the return value is the text message response. If the text fails after the media was
  delivered, `Sender` throws `PartialDeliveryException` (an `ApiException` with the text's
  reason and delay, plus `mediaResponse`): retry only the text, not the whole `send()`. A keyboard with empty text, or a refused media with empty text,
  throws `InvalidArgumentException` before any request: Instagram rejects empty messages.
- `sendFileId()` (reusable attachment IDs are not supported), `editMessage()`,
  `setCommands()` and `getUpdates()` throw `ApiException(reason: 'unsupported')`.
  `answerCallback()` is a local no-op.

### Errors

Meta's error text never reaches exceptions or logs. Classification by `error.code` and
`error_subcode`:

| Meta | `reason` / flag |
|---|---|
| 4, 17, 32, 613, 80002, 80006; HTTP 429 | `rate_limit`; delay from `X-Business-Use-Case-Usage` (minutes) or `Retry-After`, at least 60 s, header hints capped at 24 h |
| 10 / 2018278, 10 / 2534022 | `window_closed` – outside the 24-hour window |
| 100 / 2534025 | `reply_unavailable` – the comment is not eligible for a private reply |
| message "User consent is required…" (no documented code) | `consent_required` |
| 200, message "…disabled access to Instagram Direct Messaging…" (sending) or "…disabled access to instagram direct messages" (profile) | `messaging_disabled` – the owner must turn on "Allow access to messages" in Instagram |
| 190 | `invalid_token` – the integration was removed or revoked: log in again |
| 551, subcode 2018108 | `blocked` flag |
| HTTP 5xx | `api_error` (`invalid_json` for a non-JSON body, e.g. a proxy HTML page), delivery uncertain |

613 with subcodes 2018338 (flagged as abusive) and 1893016 is not throttling. A repeated
private reply or one older than 7 days has no documented code and may surface as plain
`api_error`, as does "App does not have Advanced Access" (the recipient has no role on an
app without Advanced Access). Published limits: 100 sends per second per account (10 for audio and video)
and 750 private replies per hour for posts and reels.

## Development

```bash
composer install
composer test
composer validate --strict
```

Tests use synthetic fixtures and a fake HTTP boundary: no live API or secrets are needed.
Certificate tests pin the three roots and fail 90 days before expiry.
For an optional credential-free network check, run `php scripts/curl-smoke.php`:
it uses real libcurl, checks the connected peer against CURLOPT_RESOLVE and sets an
unreachable environment proxy to verify that CDN requests bypass it. It only makes
HEAD requests and does not validate file upload or download contents.
Live bot checks are listed in [ACCEPTANCE.md](ACCEPTANCE.md).

Sources checked on 2026-09-28: [Telegram Bot API](https://core.telegram.org/bots/api),
[MAX overview](https://dev.max.ru/docs-api),
[MAX uploads](https://dev.max.ru/docs-api/methods/POST/uploads),
[MAX polling](https://dev.max.ru/docs-api/methods/GET/updates),
[MAX webhook registration](https://dev.max.ru/docs-api/methods/POST/subscriptions),
[MAX webhook removal](https://dev.max.ru/docs-api/methods/DELETE/subscriptions),
[MAX message editing](https://dev.max.ru/docs-api/methods/PUT/messages),
[MAX callback answers](https://dev.max.ru/docs-api/methods/POST/answers).
Instagram, checked on 2026-10-29 (pages under Instagram Login: the request shapes are the
same with Facebook Login, only the host and `/{accountId}` differ; login itself –
[Unified Login](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-unified-login/authentication)):
[messaging API](https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-instagram-login/messaging-api),
[private replies](https://developers.facebook.com/documentation/instagram-platform/private-replies),
[webhooks](https://developers.facebook.com/documentation/instagram-platform/webhooks/setup),
[webhook examples](https://developers.facebook.com/documentation/instagram-platform/webhooks/examples),
[user profile](https://developers.facebook.com/docs/instagram-platform/instagram-api-with-instagram-login/messaging-api/user-profile),
[comment moderation](https://developers.facebook.com/docs/instagram-platform/instagram-api-with-instagram-login/comment-moderation),
[error codes](https://developers.facebook.com/docs/messenger-platform/error-codes).
Facebook Login for Business (login URL, BISU token, `/{accountId}/…` calls) was verified
live on Graph API v26.0 on 2026-10-31; account discovery is not (see ACCEPTANCE.md).
[Package specification](SPEC.md).
