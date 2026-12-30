<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\communication\telegram;

use skeeks\cms\communication\bot\BotEvent;
use skeeks\cms\communication\bot\BotException;
use skeeks\cms\communication\bot\BotFile;
use skeeks\cms\communication\bot\BotOutgoing;
use skeeks\cms\communication\bot\BotPollResult;
use skeeks\cms\communication\bot\BotUser;
use skeeks\cms\communication\bot\MessengerDriver;
use skeeks\cms\communication\models\CmsCommConversation;

/**
 * A Telegram bot (Bot API, https://core.telegram.org/bots/api, checked
 * against version 10.3 of 24.08.2026).
 *
 * - Every update has `update_id`: it is the key of the update.
 * - Message ids are numbered per chat; a private chat id is the person's id.
 * - In groups a bot in privacy mode (the default) sees only commands to it,
 *   replies to its messages and service messages; an administrator or a bot
 *   with privacy mode off sees everything (getMe → can_read_all_group_messages).
 * - Files come as `file_id`: getFile gives a path on the file server, valid
 *   for an hour, up to 20 MB.
 * - The token is part of every address (TelegramApi never shows addresses).
 * - A group that becomes a supergroup gets a new id: the old chat is marked
 *   left, the supergroup is a new chat.
 */
class TelegramDriver extends MessengerDriver
{
    /** Updates the bot asks for (chat_member is sent only when asked). */
    public const UPDATE_TYPES = [
        'message', 'edited_message', 'channel_post', 'edited_channel_post',
        'callback_query', 'my_chat_member', 'chat_member', 'message_reaction',
    ];

    /**
     * Reactions the bot puts from the CRM: emoji allowed for ReactionTypeEmoji
     * (a bot, as a user without Premium, sets one reaction a message).
     */
    public const REACTIONS = ['👍', '❤', '🔥', '👏', '😁', '🙏', '👌', '🤝', '👀', '🎉'];

    /** Largest file the Bot API gives a bot. */
    public const DOWNLOAD_LIMIT = 20 * 1024 * 1024;
    /** Largest picture sent as a photo; larger ones go as a file. */
    public const PHOTO_LIMIT = 10 * 1024 * 1024;
    /** Longest text under a photo, a video or a document. */
    public const CAPTION_LIMIT = 1024;
    /** Longest wait of getUpdates. */
    public const POLL_TIMEOUT = 50;

    /** @var callable|null HTTP transport for tests, see TelegramApi */
    public $transport;

    private ?TelegramApi $api = null;
    /** @var array|null the bot as the last getMe() told */
    private ?array $me = null;

    public static function title(): string
    {
        return 'Telegram';
    }

    public static function channel(): string
    {
        return 'telegram';
    }

    public function attributeHints()
    {
        return array_merge(parent::attributeHints(), [
            'token' => 'Токен от @BotFather (команда /newbot или /token). Хранится зашифрованным; пустое поле оставляет сохранённый.',
            'apiUrl' => 'Пусто — '.TelegramApi::DEFAULT_URL.'. Свой адрес — для собственного сервера Bot API.',
            'proxy' => 'Если сервер не видит api.telegram.org напрямую (серверы в России). Например, http://логин:пароль@узел:порт.',
        ]);
    }

    public function api(): TelegramApi
    {
        if ($this->api === null) {
            if ((string)$this->token === '') {
                throw new BotException('Не задан токен бота Telegram.');
            }
            $this->api = new TelegramApi((string)$this->token, $this->apiUrl, $this->proxy, $this->transport);
        }

        return $this->api;
    }

    public function textLimit(): int
    {
        return 4096;
    }

    public function captionLimit(): int
    {
        return self::CAPTION_LIMIT;
    }

    public function chatInterval(string $chatType): float
    {
        // One message a second to a chat, 20 a minute to a group (core.telegram.org/bots/faq).
        return $chatType === CmsCommConversation::CHAT_PRIVATE ? 1.0 : 3.0;
    }

    public function webhookSecretHeader(): string
    {
        return 'X-Telegram-Bot-Api-Secret-Token';
    }

    public function getMe(): BotUser
    {
        $me = (array)$this->wrap(fn() => $this->api()->call('getMe'));
        $this->me = $me;

        return $this->user($me);
    }

    /**
     * What the bot card tells about the bot, from the last getMe(): what it
     * sees in groups (privacy mode) and whether it may be added to groups.
     *
     * @return array label => text
     */
    public function describeBot(): array
    {
        if ($this->me === null) {
            return [];
        }
        $rows = [];
        if (array_key_exists('can_read_all_group_messages', $this->me)) {
            $rows['Сообщения в группах'] = !empty($this->me['can_read_all_group_messages'])
                ? 'Видит все сообщения: режим приватности выключен.'
                : 'Режим приватности: бот видит только команды ему (/task@'.($this->me['username'] ?? 'бот').'), ответы на свои сообщения и служебные события. '
                .'Чтобы бот видел всю переписку группы, сделайте его администратором группы или выключите режим в @BotFather (/setprivacy → Disable) и добавьте бота в группу заново.';
        }
        if (array_key_exists('can_join_groups', $this->me)) {
            $rows['Добавление в группы'] = !empty($this->me['can_join_groups']) ? 'Разрешено.' : 'Запрещено в @BotFather (/setjoingroups).';
        }

        return $rows;
    }

    public function updateKey(array $update): ?string
    {
        return isset($update['update_id']) && is_numeric($update['update_id']) ? 'u:'.$update['update_id'] : null;
    }

    public function updateType(array $update): ?string
    {
        foreach (array_keys($update) as $key) {
            if ($key !== 'update_id') {
                return (string)$key;
            }
        }

        return null;
    }

    public function parseUpdate(array $update): array
    {
        foreach (['message' => BotEvent::MESSAGE, 'channel_post' => BotEvent::MESSAGE, 'edited_message' => BotEvent::EDITED, 'edited_channel_post' => BotEvent::EDITED] as $key => $type) {
            if (isset($update[$key]['chat'], $update[$key]['message_id'])) {
                return $this->messageEvents((array)$update[$key], $type);
            }
        }
        if (isset($update['callback_query']['from'])) {
            return $this->callbackEvents((array)$update['callback_query']);
        }
        if (isset($update['my_chat_member']['chat'], $update['my_chat_member']['new_chat_member'])) {
            return $this->botStatusEvents((array)$update['my_chat_member']);
        }
        if (isset($update['chat_member']['chat'], $update['chat_member']['new_chat_member']['user'])) {
            return $this->memberEvents((array)$update['chat_member']);
        }
        if (isset($update['message_reaction']['chat'], $update['message_reaction']['message_id'])) {
            return $this->reactionEvents((array)$update['message_reaction']);
        }

        // Anonymous reaction counts, inline queries, payments, polls and business updates: nothing to keep.
        return [];
    }

    /** getChat: the title of a group and its photo, or the photo of the person of a private chat. */
    public function chatInfo(string $chatId): ?array
    {
        $chat = (array)$this->wrap(fn() => $this->api()->call('getChat', ['chat_id' => $chatId]));
        $private = ($chat['type'] ?? '') === 'private';
        $title = $private ? '' : trim((string)($chat['title'] ?? ''));
        $photo = $chat['photo']['big_file_id'] ?? ($chat['photo']['small_file_id'] ?? null);

        return [
            'title' => $title !== '' ? $title : null,
            'photo' => is_string($photo) && $photo !== '' ? $photo : null,
            'userId' => $private && isset($chat['id']) ? (string)$chat['id'] : null,
        ];
    }

    /**
     * Administrators of a group with their photos: the Bot API does not list
     * other members (they become participants when they write or join).
     */
    public function members(string $chatId): array
    {
        $result = [];
        foreach ((array)$this->wrap(fn() => $this->api()->call('getChatAdministrators', ['chat_id' => $chatId])) as $member) {
            if (!is_array($member) || !isset($member['user']['id'])) {
                continue;
            }
            $user = $this->user((array)$member['user']);
            $user->role = ($member['status'] ?? '') === 'creator' ? 'creator' : 'admin';
            $result[] = ['user' => $user, 'photo' => $user->isBot ? null : $this->profilePhoto($user->id)];
        }

        return $result;
    }

    public function setWebhook(string $url, string $secret): void
    {
        // A bot has one webhook: setting it replaces any other receiver.
        $this->wrap(fn() => $this->api()->call('setWebhook', [
            'url' => $url,
            'secret_token' => $secret,
            'allowed_updates' => self::UPDATE_TYPES,
            'drop_pending_updates' => false,
        ]));
    }

    public function deleteWebhook(): void
    {
        $this->wrap(fn() => $this->api()->call('deleteWebhook', ['drop_pending_updates' => false]));
    }

    public function getWebhook(): array
    {
        $info = (array)$this->wrap(fn() => $this->api()->call('getWebhookInfo'));
        $error = null;
        // Telegram keeps the last delivery error after it is fixed: it is news only while updates wait for delivery.
        if (!empty($info['last_error_message']) && !empty($info['pending_update_count'])) {
            $error = date('d.m.Y H:i', (int)($info['last_error_date'] ?? time())).': '.$info['last_error_message']
                .' (ждут доставки: '.(int)$info['pending_update_count'].')';
        }

        return ['url' => !empty($info['url']) ? (string)$info['url'] : null, 'error' => $error,
            'allowedUpdates' => isset($info['allowed_updates']) && is_array($info['allowed_updates']) ? array_values($info['allowed_updates']) : null];
    }

    /** A webhook set before the bot asked for reactions (or other new kinds of updates). */
    public function webhookOutdated(array $current): bool
    {
        if (!isset($current['allowedUpdates']) || !is_array($current['allowedUpdates'])) {
            return false;
        }

        return (bool)array_diff(self::UPDATE_TYPES, $current['allowedUpdates']);
    }

    public function reactionChoices(): array
    {
        return self::REACTIONS;
    }

    /** setMessageReaction: the bot's one reaction on a message, or none. */
    public function react(string $chatId, string $messageId, ?string $emoji): void
    {
        $this->wrap(fn() => $this->api()->call('setMessageReaction', [
            'chat_id' => $chatId,
            'message_id' => (int)$messageId,
            'reaction' => $emoji !== null && $emoji !== '' ? [['type' => 'emoji', 'emoji' => $emoji]] : [],
        ]));
    }

    /** getUpdates from the stored offset; the next offset is the last update_id + 1. */
    public function poll(?string $cursor, int $timeout): BotPollResult
    {
        $timeout = max(0, min(self::POLL_TIMEOUT, $timeout));
        $updates = (array)$this->wrap(fn() => $this->api()->call('getUpdates', [
            'offset' => $cursor !== null && $cursor !== '' ? (int)$cursor : null,
            'limit' => 100,
            'timeout' => $timeout,
            'allowed_updates' => self::UPDATE_TYPES,
        ], $timeout + 20));
        $updates = array_values(array_filter($updates, 'is_array'));
        $next = $cursor;
        foreach ($updates as $update) {
            if (isset($update['update_id']) && ($next === null || (int)$update['update_id'] + 1 > (int)$next)) {
                $next = (string)((int)$update['update_id'] + 1);
            }
        }

        return new BotPollResult($updates, $next);
    }

    public function send(BotOutgoing $message): string
    {
        $params = ['chat_id' => $message->chatId, 'disable_notification' => $message->silent ?: null];
        if ($message->replyToMessageId !== null && $message->replyToMessageId !== '') {
            // A removed message must not fail the answer.
            $params['reply_parameters'] = ['message_id' => (int)$message->replyToMessageId, 'allow_sending_without_reply' => true];
        }
        if ($message->buttons && ($markup = $this->keyboard($message->buttons))) {
            $params['reply_markup'] = $markup;
        }
        [$text, $html] = $this->text($message);

        if ($message->file) {
            $path = $message->file->path ?: (string)$message->file->storageFile->rootSrc;
            $type = $message->file->type;
            $photo = $type && preg_match('~^image/(jpeg|png)$~i', $type) && is_file($path) && filesize($path) <= self::PHOTO_LIMIT;
            // Only MP4 plays in the chat; other videos stay documents.
            $video = !$photo && $type && preg_match('~^video/mp4$~i', $type);
            $params[$photo ? 'photo' : ($video ? 'video' : 'document')] = new \CURLFile($path, $type ?: 'application/octet-stream', $message->file->name);
            if ($text !== '' && mb_strlen($text) <= self::CAPTION_LIMIT) {
                $params['caption'] = $html ?? $text;
                $params['parse_mode'] = $html !== null ? 'HTML' : null;
            }
            if ($video) {
                $params['supports_streaming'] = 'true';
            }
            $method = $photo ? 'sendPhoto' : ($video ? 'sendVideo' : 'sendDocument');
            $timeout = 300;
        } else {
            $params['text'] = $html ?? $text;
            $params['parse_mode'] = $html !== null ? 'HTML' : null;
            $method = 'sendMessage';
            $timeout = 30;
        }

        try {
            $result = $this->api()->call($method, $params, $timeout);
        } catch (TelegramApiException $e) {
            throw $this->refusal($e);
        }
        if (!isset($result['message_id'])) {
            throw new \RuntimeException('Telegram не вернул id отправленного сообщения.');
        }

        return (string)$result['message_id'];
    }

    /** getFile, then the file server; never more than 20 MB (the Bot API limit). */
    public function downloadFile(string $ref): array
    {
        $file = (array)$this->wrap(fn() => $this->api()->call('getFile', ['file_id' => $ref]));
        if (empty($file['file_path'])) {
            throw new BotException('Telegram не отдал файл (больше 20 МБ или устарел).');
        }
        if (isset($file['file_size']) && (int)$file['file_size'] > self::DOWNLOAD_LIMIT) {
            throw new BotException('Файл больше 20 МБ: бот Telegram не может его скачать.');
        }
        $path = tempnam(sys_get_temp_dir(), 'tg');
        try {
            $info = $this->api()->download((string)$file['file_path'], $path, self::DOWNLOAD_LIMIT);
        } catch (TelegramApiException $e) {
            @unlink($path);
            throw new BotException($e->getMessage());
        } catch (\Throwable $e) {
            @unlink($path);
            throw $e;
        }
        $extension = strtolower(pathinfo((string)$file['file_path'], PATHINFO_EXTENSION));
        $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'mp4' => 'video/mp4', 'oga' => 'audio/ogg', 'ogg' => 'audio/ogg', 'mp3' => 'audio/mpeg', 'pdf' => 'application/pdf'];

        return ['path' => $path, 'name' => null, 'type' => $info['type'] ?? ($types[$extension] ?? null)];
    }

    /** Ends the "loading" of a pressed button; the text is shown as a notice. */
    public function answerCallback(string $callbackId, ?string $text = null): void
    {
        $this->wrap(fn() => $this->api()->call('answerCallbackQuery', [
            'callback_query_id' => $callbackId,
            'text' => $text !== null && $text !== '' ? mb_substr($text, 0, 200) : null,
        ]));
    }

    /** https://t.me/<bot>?start=<key>: the key is up to 64 characters A-Z, a-z, 0-9, _ and -. */
    public function startLink(string $payload): ?string
    {
        if (!$this->botUsername || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $payload)) {
            return null;
        }

        return 'https://t.me/'.rawurlencode(ltrim((string)$this->botUsername, '@')).'?start='.$payload;
    }

    /** @return BotEvent[] */
    private function messageEvents(array $message, string $type): array
    {
        $chat = (array)$message['chat'];
        $chatId = (string)$chat['id'];
        $chatType = $this->chatType((string)($chat['type'] ?? ''));
        $date = (int)($message['date'] ?? 0);
        $sender = $this->sender($message);

        // Service messages: the group became a supergroup (a new id), people came and went, a new title.
        if (isset($message['migrate_to_chat_id'])) {
            $event = $this->event(BotEvent::BOT_STATUS, $chatId, $chatType, $chat, $date);
            $event->botStatus = CmsCommConversation::BOT_LEFT;
            return [$event];
        }
        if (!empty($message['new_chat_members']) || isset($message['left_chat_member'])) {
            $left = isset($message['left_chat_member']);
            $event = $this->event($left ? BotEvent::MEMBERS_LEFT : BotEvent::MEMBERS_JOINED, $chatId, $chatType, $chat, $date);
            $event->sender = $sender;
            foreach ($left ? [$message['left_chat_member']] : (array)$message['new_chat_members'] as $member) {
                if (is_array($member) && isset($member['id'])) {
                    $event->members[] = $this->user($member);
                }
            }
            return $event->members ? [$event] : [];
        }
        if (isset($message['new_chat_title'])) {
            $event = $this->event(BotEvent::CHAT_TITLE, $chatId, $chatType, $chat, $date);
            $event->chatTitle = (string)$message['new_chat_title'];
            $event->sender = $sender;
            return [$event];
        }
        $text = isset($message['text']) ? $this->withLinks((string)$message['text'], (array)($message['entities'] ?? []))
            : (isset($message['caption']) ? $this->withLinks((string)$message['caption'], (array)($message['caption_entities'] ?? [])) : null);

        // "/start <key>" in a private chat: the person opened the bot (a link with ?start=).
        if ($type === BotEvent::MESSAGE && $chatType === CmsCommConversation::CHAT_PRIVATE && $text !== null && preg_match('~^/start(?:@\w+)?(?:\s+(\S+))?\s*$~u', $text, $m)) {
            $event = $this->event(BotEvent::STARTED, $chatId, $chatType, $chat, $date);
            $event->sender = $sender;
            $event->payload = isset($m[1]) && $m[1] !== '' ? $m[1] : null;
            return [$event];
        }

        $event = $this->event($type, $chatId, $chatType, $chat, $date);
        $event->sender = $sender;
        $event->messageId = (string)$message['message_id'];
        if ($type === BotEvent::EDITED && !empty($message['edit_date'])) {
            $event->date = (int)$message['edit_date'];
        }
        $event->text = (string)$text;
        if (isset($message['reply_to_message']['message_id'])) {
            $event->replyToMessageId = (string)$message['reply_to_message']['message_id'];
        }
        $event->forwardedFrom = $this->origin($message['forward_origin'] ?? null);

        $notes = [];
        if (!empty($message['photo']) && is_array($message['photo'])) {
            // Sizes go from small to large: the last one is the original.
            $photo = (array)end($message['photo']);
            if (!empty($photo['file_id'])) {
                $event->files[] = new BotFile((string)$photo['file_id'], 'photo-'.($photo['file_unique_id'] ?? $event->messageId).'.jpg', BotFile::KIND_IMAGE, 'image/jpeg',
                    isset($photo['file_size']) ? (int)$photo['file_size'] : null);
            }
        }
        // An animation is also given as a document: it is one file.
        $kinds = [
            'animation' => [BotFile::KIND_VIDEO, 'animation.mp4'],
            'document' => [BotFile::KIND_FILE, 'файл'],
            'video' => [BotFile::KIND_VIDEO, 'video.mp4'],
            'video_note' => [BotFile::KIND_VIDEO, 'video-note.mp4'],
            'voice' => [BotFile::KIND_AUDIO, 'voice.ogg'],
            'audio' => [BotFile::KIND_AUDIO, 'audio.mp3'],
        ];
        foreach ($kinds as $key => [$kind, $name]) {
            if ($key === 'document' && isset($message['animation'])) {
                continue;
            }
            $file = $message[$key] ?? null;
            if (is_array($file) && !empty($file['file_id'])) {
                $event->files[] = new BotFile((string)$file['file_id'], (string)($file['file_name'] ?? $name), $kind,
                    isset($file['mime_type']) ? (string)$file['mime_type'] : null, isset($file['file_size']) ? (int)$file['file_size'] : null);
            }
        }
        if (isset($message['sticker'])) {
            $notes[] = trim('Стикер '.($message['sticker']['emoji'] ?? ''));
        }
        if (isset($message['venue'])) {
            $notes[] = 'Место: '.trim(($message['venue']['title'] ?? '').', '.($message['venue']['address'] ?? ''), ', ');
        } elseif (isset($message['location'])) {
            $notes[] = 'Геопозиция: '.($message['location']['latitude'] ?? '').', '.($message['location']['longitude'] ?? '');
        }
        if (isset($message['poll']['question'])) {
            $notes[] = 'Опрос: '.$message['poll']['question'];
        }
        if (isset($message['dice'])) {
            $notes[] = trim(($message['dice']['emoji'] ?? '').' '.($message['dice']['value'] ?? ''));
        }
        if (isset($message['contact']) && is_array($message['contact'])) {
            $event->contact = $this->contact($message['contact'], $chatType, $sender);
        }
        if ($notes) {
            $event->text = trim($event->text."\n".implode("\n", $notes));
        }
        if ($event->text === '' && !$event->files && !$event->contact) {
            // Pins, photos of the chat, timers, topics, payments: no message to keep.
            return [];
        }

        return [$event];
    }

    /** @return BotEvent[] */
    private function callbackEvents(array $query): array
    {
        $message = is_array($query['message'] ?? null) ? $query['message'] : [];
        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : ['id' => $query['from']['id'] ?? null, 'type' => 'private'];
        if (!isset($chat['id'])) {
            return [];
        }
        $event = $this->event(BotEvent::CALLBACK, (string)$chat['id'], $this->chatType((string)($chat['type'] ?? 'private')), $chat, (int)($message['date'] ?? 0));
        $event->sender = $this->user((array)$query['from']);
        $event->payload = isset($query['data']) ? (string)$query['data'] : null;
        $event->callbackId = isset($query['id']) ? (string)$query['id'] : null;
        $event->messageId = isset($message['message_id']) ? (string)$message['message_id'] : null;
        $event->date = $event->date ?: time();

        return [$event];
    }

    /**
     * message_reaction: a person changed their reactions on a message (the bot
     * gets them as an administrator of a group, and in private chats). The
     * new set replaces the old one; custom and paid reactions have no emoji
     * and are left out. A reaction of an anonymous admin comes from the chat.
     */
    private function reactionEvents(array $change): array
    {
        $chat = (array)$change['chat'];
        $event = $this->event(BotEvent::REACTION, (string)$chat['id'], $this->chatType((string)($chat['type'] ?? 'private')), $chat, (int)($change['date'] ?? 0));
        $event->messageId = (string)$change['message_id'];
        if (isset($change['user']['id'])) {
            $event->sender = $this->user((array)$change['user']);
        } elseif (isset($change['actor_chat']['id'])) {
            $event->sender = new BotUser((string)$change['actor_chat']['id'], trim((string)($change['actor_chat']['title'] ?? '')), null, false);
        } else {
            return [];
        }
        foreach ((array)($change['new_reaction'] ?? []) as $reaction) {
            if (is_array($reaction) && ($reaction['type'] ?? '') === 'emoji' && !empty($reaction['emoji'])) {
                $event->reactions[] = (string)$reaction['emoji'];
            }
        }
        $event->date = $event->date ?: time();

        return [$event];
    }

    /** my_chat_member: the bot was blocked or unblocked in a private chat, added, promoted or removed in a group. */
    private function botStatusEvents(array $change): array
    {
        $chat = (array)$change['chat'];
        $chatType = $this->chatType((string)($chat['type'] ?? ''));
        $status = (string)($change['new_chat_member']['status'] ?? '');
        $date = (int)($change['date'] ?? 0);
        if ($chatType === CmsCommConversation::CHAT_PRIVATE) {
            $event = $this->event(in_array($status, ['kicked', 'left'], true) ? BotEvent::STOPPED : BotEvent::STARTED, (string)$chat['id'], $chatType, $chat, $date);
            $event->sender = isset($change['from']) ? $this->user((array)$change['from']) : null;
            return [$event];
        }
        $event = $this->event(BotEvent::BOT_STATUS, (string)$chat['id'], $chatType, $chat, $date);
        $event->sender = isset($change['from']) ? $this->user((array)$change['from']) : null;
        if (in_array($status, ['left', 'kicked'], true) || ($status === 'restricted' && empty($change['new_chat_member']['is_member']))) {
            $event->botStatus = CmsCommConversation::BOT_LEFT;
        } elseif (in_array($status, ['administrator', 'creator'], true)) {
            $event->botStatus = CmsCommConversation::BOT_ADMIN;
            $rights = [];
            foreach ((array)$change['new_chat_member'] as $key => $value) {
                if (str_starts_with((string)$key, 'can_') && $value === true) {
                    $rights[] = (string)$key;
                }
            }
            $event->botPermissions = $rights;
        } else {
            $event->botStatus = CmsCommConversation::BOT_MEMBER;
            $event->botPermissions = [];
        }

        return [$event];
    }

    /** chat_member (the bot is an administrator): a person joined, left or got another role. */
    private function memberEvents(array $change): array
    {
        $chat = (array)$change['chat'];
        $new = (array)$change['new_chat_member'];
        $status = (string)($new['status'] ?? '');
        $in = in_array($status, ['creator', 'administrator', 'member'], true) || ($status === 'restricted' && !empty($new['is_member']));
        $event = $this->event($in ? BotEvent::MEMBERS_JOINED : BotEvent::MEMBERS_LEFT, (string)$chat['id'], $this->chatType((string)($chat['type'] ?? '')), $chat, (int)($change['date'] ?? 0));
        $user = $this->user((array)$new['user']);
        $user->role = $status === 'creator' ? 'creator' : ($status === 'administrator' ? 'admin' : 'member');
        $event->members = [$user];
        $event->sender = isset($change['from']) ? $this->user((array)$change['from']) : null;

        return [$event];
    }

    private function event(string $type, string $chatId, string $chatType, array $chat, int $date): BotEvent
    {
        $event = new BotEvent($type, $chatId, $chatType);
        $title = trim((string)($chat['title'] ?? ''));
        $event->chatTitle = $chatType !== CmsCommConversation::CHAT_PRIVATE && $title !== '' ? $title : null;
        $event->date = $date;

        return $event;
    }

    /** The author: a person, or the chat a message was sent on behalf of (a channel, an anonymous administrator). */
    private function sender(array $message): ?BotUser
    {
        if (isset($message['sender_chat']['id'])) {
            $chat = (array)$message['sender_chat'];
            return new BotUser((string)$chat['id'], (string)($chat['title'] ?? ''), isset($chat['username']) ? (string)$chat['username'] : null);
        }

        return isset($message['from']['id']) ? $this->user((array)$message['from']) : null;
    }

    private function user(array $data): BotUser
    {
        $name = trim(trim((string)($data['first_name'] ?? '')).' '.trim((string)($data['last_name'] ?? '')));

        return new BotUser((string)($data['id'] ?? ''), $name, isset($data['username']) ? (string)$data['username'] : null, !empty($data['is_bot']));
    }

    private function chatType(string $type): string
    {
        return ['private' => CmsCommConversation::CHAT_PRIVATE, 'group' => CmsCommConversation::CHAT_GROUP, 'supergroup' => CmsCommConversation::CHAT_GROUP,
            'channel' => CmsCommConversation::CHAT_CHANNEL][$type] ?? CmsCommConversation::CHAT_GROUP;
    }

    /** Who wrote a forwarded message originally. */
    private function origin($origin): ?string
    {
        if (!is_array($origin)) {
            return null;
        }
        switch ($origin['type'] ?? '') {
            case 'user':
                return isset($origin['sender_user']) ? ($this->user((array)$origin['sender_user'])->name ?: 'пользователя Telegram') : null;
            case 'hidden_user':
                return (string)($origin['sender_user_name'] ?? 'скрытого пользователя');
            case 'chat':
                return (string)($origin['sender_chat']['title'] ?? 'другого чата');
            case 'channel':
                return (string)($origin['chat']['title'] ?? 'канала');
        }

        return 'другого чата';
    }

    /**
     * A shared contact. Its phone is the sender's own only in a private chat
     * and when `user_id` is the sender (a forwarded contact is someone else's).
     */
    private function contact(array $contact, string $chatType, ?BotUser $sender): ?array
    {
        $phone = preg_replace('/\D+/', '', (string)($contact['phone_number'] ?? ''));
        if ($phone === '') {
            return null;
        }
        $userId = isset($contact['user_id']) ? (string)$contact['user_id'] : null;
        $name = trim(trim((string)($contact['first_name'] ?? '')).' '.trim((string)($contact['last_name'] ?? '')));

        return [
            'phone' => $phone,
            'name' => $name !== '' ? $name : null,
            'userId' => $userId,
            'verified' => $chatType === CmsCommConversation::CHAT_PRIVATE && $userId !== null && $sender !== null && $userId === $sender->id,
        ];
    }

    /** Hidden links (text_link) are written out after their words: "сайт (https://…)". Offsets are UTF-16 units. */
    private function withLinks(string $text, array $entities): string
    {
        $links = array_values(array_filter($entities, static fn($e) => is_array($e) && ($e['type'] ?? '') === 'text_link' && !empty($e['url'])));
        if (!$links) {
            return $text;
        }
        usort($links, static fn($a, $b) => (int)$b['offset'] - (int)$a['offset']);
        $utf16 = mb_convert_encoding($text, 'UTF-16LE', 'UTF-8');
        foreach ($links as $link) {
            $end = ((int)$link['offset'] + (int)$link['length']) * 2;
            if ($end > strlen($utf16)) {
                continue;
            }
            $utf16 = substr($utf16, 0, $end).mb_convert_encoding(' ('.$link['url'].')', 'UTF-16LE', 'UTF-8').substr($utf16, $end);
        }

        return mb_convert_encoding($utf16, 'UTF-8', 'UTF-16LE');
    }

    /** The photo of a person (getUserProfilePhotos, the newest one, its largest size), or null. */
    private function profilePhoto(string $userId): ?string
    {
        try {
            $photos = (array)$this->api()->call('getUserProfilePhotos', ['user_id' => (int)$userId, 'limit' => 1]);
        } catch (TelegramApiException $e) {
            return null;
        }
        $sizes = (array)($photos['photos'][0] ?? []);
        $largest = $sizes ? (array)end($sizes) : [];

        return !empty($largest['file_id']) ? (string)$largest['file_id'] : null;
    }

    /** @return array{0: string, 1: string|null} plain text and the same text as Telegram HTML (null — none) */
    private function text(BotOutgoing $message): array
    {
        $text = (string)$message->text;
        if ($message->html === null || trim($message->html) === '') {
            return [$text, null];
        }
        $html = TelegramHtml::convert($message->html);

        return [$text, $html !== '' ? $html : null];
    }

    /** Buttons of the common form: "Поделиться номером" is a reply keyboard, the others inline buttons. */
    private function keyboard(array $rows): ?array
    {
        $inline = [];
        $contact = [];
        foreach ($rows as $row) {
            $buttons = [];
            foreach (isset($row['text']) ? [$row] : (array)$row as $button) {
                $text = (string)($button['text'] ?? '');
                if ($text === '') {
                    continue;
                }
                if (!empty($button['contact'])) {
                    // Works only in private chats; the reply carries the person's own contact.
                    $contact[] = [['text' => $text, 'request_contact' => true]];
                } elseif (!empty($button['url'])) {
                    $buttons[] = ['text' => $text, 'url' => (string)$button['url']];
                } elseif (isset($button['callback']) && strlen((string)$button['callback']) >= 1 && strlen((string)$button['callback']) <= 64) {
                    $buttons[] = ['text' => $text, 'callback_data' => (string)$button['callback']];
                }
            }
            if ($buttons) {
                $inline[] = $buttons;
            }
        }
        // One message has one keyboard: the contact request wins, it is the reason of such a message.
        if ($contact) {
            return ['keyboard' => $contact, 'resize_keyboard' => true, 'one_time_keyboard' => true];
        }

        return $inline ? ['inline_keyboard' => $inline] : null;
    }

    /** An API error as a refusal (nothing sent) of the common contract. */
    private function refusal(TelegramApiException $e): BotException
    {
        if ($e->status === 429) {
            return BotException::rateLimited($e->retryAfter ?: 1);
        }
        if ($e->status >= 500) {
            // A server error of a send leaves its outcome unknown: not a refusal.
            throw new \RuntimeException('Telegram ответил ошибкой сервера: '.$e->status, 0, $e);
        }
        if ($e->migrateToChatId !== null) {
            return new BotException('Группа стала супергруппой (новый id '.$e->migrateToChatId.'): пишите в её новый чат.');
        }
        $message = 'Telegram отказал: '.$e->getMessage();

        return $e->status === 403 ? BotException::blocked($message) : new BotException($message);
    }

    /** Calls that only read or set up: API errors become BotException. */
    private function wrap(callable $call)
    {
        try {
            return $call();
        } catch (TelegramApiException $e) {
            throw $this->refusal($e);
        }
    }
}
