# CMS Communication Telegram driver

Read README.md, then `cms-communication` README.md and ARCHITECTURE.md
(section "Мессенджеры и боты"). Follow the active shared-vendor
skeeks-cms-package-development skill (`references/messenger-bots.md`).

This package only speaks the Telegram Bot API: `TelegramDriver` turns
updates into `bot\BotEvent`, sends one `bot\BotOutgoing`, downloads files,
manages the webhook and polls; `TelegramApi` is the HTTP layer and
`TelegramHtml` the formatting Telegram renders. Storing, ordering,
conversations, identities, files, rights and notifications belong to
`cms-communication`; never add them here.

The token is part of every Bot API address (`/bot<token>/…`): never log,
print or put an address into an exception; API descriptions and curl errors
are cleared of the token. API refusals become `bot\BotException`
(429 → `retryAfter`, 403 → `blocked`); 5xx and network errors leave the
outcome unknown. The update key is `update_id`.

Never call getUpdates or setWebhook for a bot that works on a site: either
takes its updates away. Tests use a recorded transport (`tests/telegram.php`);
the live check (`tests/telegram-live-poll.php`) polls only a new test bot
without a webhook and never sends. No external sends, release, commit or
deployment are implied by a local code change.
