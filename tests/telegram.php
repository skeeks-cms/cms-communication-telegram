<?php
/**
 * The Telegram driver against a recorded HTTP transport: updates and answers
 * shaped by the Bot API 10.3 documentation (core.telegram.org/bots/api).
 * No network, no database.
 *
 * Usage: php tests/telegram.php [vendor/autoload.php]
 */

$autoloadCandidates = array_filter([$argv[1] ?? null, dirname(__DIR__, 3).'/autoload.php', '/app/vendor/autoload.php']);
foreach ($autoloadCandidates as $autoload) {
    if (is_file($autoload)) {
        require $autoload;
        require_once dirname($autoload).'/yiisoft/yii2/Yii.php';
        break;
    }
}
Yii::setAlias('@skeeks/cms/communication', dirname(__DIR__, 2).'/cms-communication/src');
Yii::setAlias('@skeeks/cms/communication/telegram', dirname(__DIR__).'/src');

use skeeks\cms\communication\bot\BotEvent;
use skeeks\cms\communication\bot\BotException;
use skeeks\cms\communication\bot\BotOutgoing;
use skeeks\cms\communication\send\SendFile;
use skeeks\cms\communication\telegram\TelegramDriver;
use skeeks\cms\communication\telegram\TelegramHtml;

function tgExpect($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

new \yii\console\Application(['id' => 'cms-communication-telegram', 'basePath' => sys_get_temp_dir()]);

$token = '123456789:AAH-secret_Token';
$requests = [];
$responses = [];
$transport = static function (string $method, string $url, array $headers, $body, array $options) use (&$requests, &$responses) {
    $requests[] = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body, 'options' => $options];
    $response = array_shift($responses) ?? ['status' => 200, 'body' => '{"ok":true,"result":true}'];
    if (isset($options['sink']) && isset($response['file'])) {
        file_put_contents($options['sink'], $response['file']);
    }
    return $response + ['headers' => []];
};
$ok = static fn($result) => ['status' => 200, 'body' => json_encode(['ok' => true, 'result' => $result], JSON_UNESCAPED_UNICODE)];
$error = static fn(int $code, string $description, array $parameters = []) => ['status' => $code,
    'body' => json_encode(['ok' => false, 'error_code' => $code, 'description' => $description] + ($parameters ? ['parameters' => $parameters] : []), JSON_UNESCAPED_UNICODE)];
$params = static fn(array $request) => is_string($request['body']) ? json_decode($request['body'], true) : $request['body'];
$method = static fn(array $request) => substr($request['url'], strrpos($request['url'], '/') + 1);

$driver = new TelegramDriver(['token' => $token, 'botId' => '7000000001', 'botUsername' => 'skeeks_test_bot', 'transport' => $transport]);
tgExpect(TelegramDriver::channel() === 'telegram' && $driver->textLimit() === 4096 && $driver->chatInterval('private') === 1.0 && $driver->chatInterval('group') === 3.0
    && $driver->webhookSecretHeader() === 'X-Telegram-Bot-Api-Secret-Token', 'Limits and header of Telegram.');

// getMe: the address carries the token (the protocol), privacy mode goes to the card.
$responses[] = $ok(['id' => 7000000001, 'is_bot' => true, 'first_name' => 'SkeekS', 'username' => 'skeeks_test_bot',
    'can_join_groups' => true, 'can_read_all_group_messages' => false, 'supports_inline_queries' => false]);
$me = $driver->getMe();
tgExpect($me->id === '7000000001' && $me->username === 'skeeks_test_bot' && $me->isBot, 'getMe reads the bot.');
tgExpect($requests[0]['url'] === 'https://api.telegram.org/bot'.$token.'/getMe' && $requests[0]['method'] === 'POST', 'Methods are POST to /bot<token>/<method>.');
$card = $driver->describeBot();
tgExpect(strpos($card['Сообщения в группах'], 'Режим приватности') === 0 && strpos($card['Сообщения в группах'], '/setprivacy') !== false
    && $card['Добавление в группы'] === 'Разрешено.', 'The card tells what the bot sees in groups.');

// A wrong token: the refusal never repeats the token.
$responses[] = $error(401, 'Unauthorized: token '.$token.' is invalid');
try {
    $driver->getMe();
    tgExpect(false, 'A wrong token must be refused.');
} catch (BotException $e) {
    tgExpect(strpos($e->getMessage(), $token) === false && strpos($e->getMessage(), 'Unauthorized') !== false, 'The token is cut out of an API error.');
}

// A private message: a reply, a forward from a person, a hidden link written out.
$private = ['update_id' => 900001, 'message' => [
    'message_id' => 15, 'date' => 1792831669,
    'from' => ['id' => 5507027, 'is_bot' => false, 'first_name' => 'Александр', 'last_name' => 'Семенов', 'username' => 'semenov', 'language_code' => 'ru'],
    'chat' => ['id' => 5507027, 'type' => 'private', 'first_name' => 'Александр', 'last_name' => 'Семенов', 'username' => 'semenov'],
    'text' => '😀 Смотрите сайт',
    'entities' => [['type' => 'text_link', 'offset' => 12, 'length' => 4, 'url' => 'https://site.ru/']],
    'reply_to_message' => ['message_id' => 12, 'date' => 1, 'chat' => ['id' => 5507027, 'type' => 'private'], 'text' => 'старое'],
    'forward_origin' => ['type' => 'user', 'date' => 1, 'sender_user' => ['id' => 9, 'is_bot' => false, 'first_name' => 'Пётр']],
]];
tgExpect($driver->updateKey($private) === 'u:900001' && $driver->updateType($private) === 'message', 'The key is update_id: a repeated delivery has the same one.');
tgExpect($driver->updateKey($private) === $driver->updateKey(json_decode(json_encode($private), true)), 'The same update again gives the same key.');
[$event] = $driver->parseUpdate($private);
tgExpect($event->type === BotEvent::MESSAGE && $event->chatId === '5507027' && $event->chatType === 'private' && $event->chatTitle === null
    && $event->messageId === '15' && $event->date === 1792831669 && $event->replyToMessageId === '12' && $event->forwardedFrom === 'Пётр'
    && $event->sender->name === 'Александр Семенов' && $event->sender->username === 'semenov' && $event->text === '😀 Смотрите сайт (https://site.ru/)',
    'A private message in the common form; offsets of a hidden link count UTF-16 units.');

// A supergroup message with a photo, a document with a caption; an edit; an anonymous administrator.
$group = ['update_id' => 900002, 'message' => [
    'message_id' => 301, 'date' => 1792831700, 'from' => ['id' => 7, 'is_bot' => false, 'first_name' => 'Анна'],
    'chat' => ['id' => -1001234567890, 'type' => 'supergroup', 'title' => 'Компания / site.ru'],
    'photo' => [
        ['file_id' => 'AgAD-small', 'file_unique_id' => 'uq1', 'file_size' => 1200, 'width' => 90, 'height' => 60],
        ['file_id' => 'AgAD-large', 'file_unique_id' => 'uq2', 'file_size' => 120000, 'width' => 1280, 'height' => 853],
    ],
    'caption' => 'Макет',
]];
[$photo] = $driver->parseUpdate($group);
tgExpect($photo->chatType === 'group' && $photo->chatTitle === 'Компания / site.ru' && $photo->text === 'Макет' && count($photo->files) === 1
    && $photo->files[0]->ref === 'AgAD-large' && $photo->files[0]->kind === 'image' && $photo->files[0]->name === 'photo-uq2.jpg' && $photo->files[0]->size === 120000,
    'A group photo: the largest size, the caption is the text, the title comes with the message.');
$document = ['update_id' => 900003, 'message' => ['message_id' => 302, 'date' => 1, 'from' => ['id' => 7, 'is_bot' => false, 'first_name' => 'Анна'],
    'chat' => ['id' => -1001234567890, 'type' => 'supergroup', 'title' => 'Компания / site.ru'],
    'document' => ['file_id' => 'BQAD-doc', 'file_unique_id' => 'd1', 'file_name' => 'ТЗ.docx', 'mime_type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'file_size' => 2048]]];
[$doc] = $driver->parseUpdate($document);
tgExpect($doc->files[0]->name === 'ТЗ.docx' && $doc->files[0]->kind === 'file' && $doc->files[0]->size === 2048 && $doc->text === '', 'A document keeps its name, type and size.');
$animation = ['update_id' => 900004, 'message' => ['message_id' => 303, 'date' => 1, 'from' => ['id' => 7, 'is_bot' => false, 'first_name' => 'Анна'],
    'chat' => ['id' => -100, 'type' => 'group', 'title' => 'Г'], 'animation' => ['file_id' => 'CgAD', 'file_unique_id' => 'a', 'file_name' => 'x.mp4', 'duration' => 1, 'width' => 1, 'height' => 1],
    'document' => ['file_id' => 'CgAD', 'file_unique_id' => 'a', 'file_name' => 'x.mp4'],
    'voice' => ['file_id' => 'AwAD', 'file_unique_id' => 'v', 'duration' => 2, 'mime_type' => 'audio/ogg']]];
[$anim] = $driver->parseUpdate($animation);
tgExpect(count($anim->files) === 2 && $anim->files[0]->kind === 'video' && $anim->files[1]->name === 'voice.ogg' && $anim->files[1]->mime === 'audio/ogg',
    'An animation is one file (not a document too); a voice message is audio.');
$edit = ['update_id' => 900005, 'edited_message' => $group['message'] + ['edit_date' => 1792831800]];
$edit['edited_message']['caption'] = 'Макет v2';
[$edited] = $driver->parseUpdate($edit);
tgExpect($edited->type === BotEvent::EDITED && $edited->messageId === '301' && $edited->text === 'Макет v2' && $edited->date === 1792831800
    && $driver->updateKey($edit) === 'u:900005', 'An edit: the same message id, its own update id and time.');
[$anon] = $driver->parseUpdate(['update_id' => 900006, 'message' => ['message_id' => 304, 'date' => 1, 'from' => ['id' => 1087968824, 'is_bot' => true, 'first_name' => 'Group', 'username' => 'GroupAnonymousBot'],
    'sender_chat' => ['id' => -1001234567890, 'type' => 'supergroup', 'title' => 'Компания / site.ru'], 'chat' => ['id' => -1001234567890, 'type' => 'supergroup', 'title' => 'Компания / site.ru'], 'text' => 'от администратора']]);
tgExpect($anon->sender->id === '-1001234567890' && $anon->sender->name === 'Компания / site.ru' && !$anon->sender->isBot, 'An anonymous administrator writes as the group.');
[$post] = $driver->parseUpdate(['update_id' => 900007, 'channel_post' => ['message_id' => 5, 'date' => 1, 'sender_chat' => ['id' => -1009, 'type' => 'channel', 'title' => 'Канал'],
    'chat' => ['id' => -1009, 'type' => 'channel', 'title' => 'Канал'], 'text' => 'Новость']]);
tgExpect($post->chatType === 'channel' && $post->text === 'Новость', 'A channel post.');
[$misc] = $driver->parseUpdate(['update_id' => 900008, 'message' => ['message_id' => 305, 'date' => 1, 'from' => ['id' => 7, 'is_bot' => false, 'first_name' => 'Анна'],
    'chat' => ['id' => -100, 'type' => 'group', 'title' => 'Г'], 'sticker' => ['file_id' => 's', 'file_unique_id' => 's', 'type' => 'regular', 'width' => 1, 'height' => 1, 'is_animated' => false, 'is_video' => false, 'emoji' => '👍'],
    'venue' => ['location' => ['latitude' => 55.75, 'longitude' => 37.61], 'title' => 'Офис', 'address' => 'Тверская, 1'], 'location' => ['latitude' => 55.75, 'longitude' => 37.61]]]);
tgExpect($misc->text === "Стикер 👍\nМесто: Офис, Тверская, 1" && !$misc->files, 'A sticker and a place are written out, not downloaded.');

// Service messages: members, the title, the migration to a supergroup; a pin is skipped.
$events = static fn(array $u) => $driver->parseUpdate($u);
$chat = ['id' => -4001, 'type' => 'group', 'title' => 'Компания / site.ru'];
[$joined] = $events(['update_id' => 1, 'message' => ['message_id' => 1, 'date' => 1, 'from' => ['id' => 7, 'is_bot' => false, 'first_name' => 'Анна'], 'chat' => $chat,
    'new_chat_members' => [['id' => 9, 'is_bot' => false, 'first_name' => 'Новый'], ['id' => 7000000001, 'is_bot' => true, 'first_name' => 'SkeekS', 'username' => 'skeeks_test_bot']]]]);
[$left] = $events(['update_id' => 2, 'message' => ['message_id' => 2, 'date' => 1, 'from' => ['id' => 9, 'is_bot' => false, 'first_name' => 'Новый'], 'chat' => $chat, 'left_chat_member' => ['id' => 9, 'is_bot' => false, 'first_name' => 'Новый']]]);
[$title] = $events(['update_id' => 3, 'message' => ['message_id' => 3, 'date' => 1, 'from' => ['id' => 7, 'is_bot' => false, 'first_name' => 'Анна'], 'chat' => $chat, 'new_chat_title' => 'Компания / new.ru']]);
[$migrated] = $events(['update_id' => 4, 'message' => ['message_id' => 4, 'date' => 1, 'from' => ['id' => 7, 'is_bot' => false, 'first_name' => 'Анна'], 'chat' => $chat, 'migrate_to_chat_id' => -1004001]]);
tgExpect($joined->type === BotEvent::MEMBERS_JOINED && count($joined->members) === 2 && $joined->members[1]->id === '7000000001'
    && $left->type === BotEvent::MEMBERS_LEFT && $left->members[0]->id === '9' && $title->chatTitle === 'Компания / new.ru'
    && $migrated->type === BotEvent::BOT_STATUS && $migrated->botStatus === 'left' && $migrated->chatId === '-4001',
    'Members, the bot among them, a title; the old group of a supergroup is left.');
tgExpect($events(['update_id' => 5, 'message' => ['message_id' => 5, 'date' => 1, 'from' => ['id' => 7, 'is_bot' => false, 'first_name' => 'А'], 'chat' => $chat, 'pinned_message' => ['message_id' => 1, 'date' => 1, 'chat' => $chat]]]) === []
    && $events(['update_id' => 6, 'message_reaction' => ['chat' => $chat, 'message_id' => 1, 'date' => 1, 'old_reaction' => [], 'new_reaction' => []]]) === []
    && $driver->updateKey(['message' => []]) === null, 'Pins and reactions are skipped; an update without id is not stored.');

// The bot in a group (my_chat_member), a person's role (chat_member), blocked in a private chat.
$botMember = static fn(string $status, array $extra = []) => ['update_id' => 10, 'my_chat_member' => ['chat' => $chat, 'from' => ['id' => 7, 'is_bot' => false, 'first_name' => 'Анна'], 'date' => 1792832000,
    'old_chat_member' => ['status' => 'left', 'user' => ['id' => 7000000001, 'is_bot' => true, 'first_name' => 'SkeekS']],
    'new_chat_member' => ['status' => $status, 'user' => ['id' => 7000000001, 'is_bot' => true, 'first_name' => 'SkeekS']] + $extra]];
[$added] = $events($botMember('member'));
[$admin] = $events($botMember('administrator', ['can_be_edited' => false, 'is_anonymous' => false, 'can_manage_chat' => true, 'can_delete_messages' => true, 'can_invite_users' => false]));
[$kicked] = $events($botMember('kicked', ['until_date' => 0]));
tgExpect($added->botStatus === 'member' && $admin->botStatus === 'admin' && $admin->botPermissions === ['can_manage_chat', 'can_delete_messages']
    && $kicked->botStatus === 'left' && $added->chatTitle === 'Компания / site.ru' && $added->date === 1792832000, 'The bot added, made administrator, removed.');
[$blocked] = $events(['update_id' => 11, 'my_chat_member' => ['chat' => ['id' => 5507027, 'type' => 'private', 'first_name' => 'А'], 'from' => ['id' => 5507027, 'is_bot' => false, 'first_name' => 'А'], 'date' => 1,
    'old_chat_member' => ['status' => 'member', 'user' => ['id' => 7000000001, 'is_bot' => true, 'first_name' => 'SkeekS']], 'new_chat_member' => ['status' => 'kicked', 'user' => ['id' => 7000000001, 'is_bot' => true, 'first_name' => 'SkeekS'], 'until_date' => 0]]]);
tgExpect($blocked->type === BotEvent::STOPPED && $blocked->sender->id === '5507027', 'A person blocked the bot.');
[$promoted] = $events(['update_id' => 12, 'chat_member' => ['chat' => $chat, 'from' => ['id' => 7, 'is_bot' => false, 'first_name' => 'Анна'], 'date' => 1,
    'old_chat_member' => ['status' => 'member', 'user' => ['id' => 9, 'is_bot' => false, 'first_name' => 'Иван']],
    'new_chat_member' => ['status' => 'administrator', 'user' => ['id' => 9, 'is_bot' => false, 'first_name' => 'Иван'], 'can_be_edited' => true]]]);
tgExpect($promoted->type === BotEvent::MEMBERS_JOINED && $promoted->members[0]->role === 'admin', 'A person made administrator keeps the role.');

// /start with a key, a shared contact (own and forwarded), a button press.
[$start] = $events(['update_id' => 20, 'message' => ['message_id' => 1, 'date' => 1, 'from' => ['id' => 5507027, 'is_bot' => false, 'first_name' => 'А'],
    'chat' => ['id' => 5507027, 'type' => 'private', 'first_name' => 'А'], 'text' => '/start Ab_9-key', 'entities' => [['type' => 'bot_command', 'offset' => 0, 'length' => 6]]]]);
[$plainStart] = $events(['update_id' => 21, 'message' => ['message_id' => 2, 'date' => 1, 'from' => ['id' => 5507027, 'is_bot' => false, 'first_name' => 'А'], 'chat' => ['id' => 5507027, 'type' => 'private'], 'text' => '/start']]);
[$groupStart] = $events(['update_id' => 22, 'message' => ['message_id' => 3, 'date' => 1, 'from' => ['id' => 7, 'is_bot' => false, 'first_name' => 'А'], 'chat' => $chat, 'text' => '/start@skeeks_test_bot x']]);
tgExpect($start->type === BotEvent::STARTED && $start->payload === 'Ab_9-key' && $plainStart->type === BotEvent::STARTED && $plainStart->payload === null
    && $groupStart->type === BotEvent::MESSAGE, 'A start in a private chat carries the key; in a group it is a message.');
$contact = static fn(int $owner, string $type = 'private') => ['update_id' => 30 + $owner, 'message' => ['message_id' => 40 + $owner, 'date' => 1,
    'from' => ['id' => 5507027, 'is_bot' => false, 'first_name' => 'Анна'], 'chat' => ['id' => $type === 'private' ? 5507027 : -4001, 'type' => $type],
    'contact' => ['phone_number' => '+7 (999) 123-45-67', 'first_name' => 'Анна', 'last_name' => 'Клиентова', 'user_id' => $owner]]];
[$own] = $events($contact(5507027));
[$foreign] = $events($contact(8));
[$inGroup] = $events($contact(5507027, 'group'));
tgExpect($own->contact === ['phone' => '79991234567', 'name' => 'Анна Клиентова', 'userId' => '5507027', 'verified' => true], 'The sender\'s own contact is verified.');
tgExpect($foreign->contact['verified'] === false && $inGroup->contact['verified'] === false, 'Someone else\'s contact, or one in a group, is not verified.');
[$press] = $events(['update_id' => 50, 'callback_query' => ['id' => '4382bfdwdsb323b2d9', 'from' => ['id' => 5507027, 'is_bot' => false, 'first_name' => 'А'], 'chat_instance' => '1',
    'data' => 'unsubscribe', 'message' => ['message_id' => 77, 'date' => 1792832200, 'chat' => ['id' => 5507027, 'type' => 'private']]]]);
tgExpect($press->type === BotEvent::CALLBACK && $press->payload === 'unsubscribe' && $press->callbackId === '4382bfdwdsb323b2d9' && $press->messageId === '77', 'A button press.');

// Sending: HTML Telegram renders, a reply that survives a removed message, buttons.
$requests = [];
$responses = [$ok(['message_id' => 501, 'date' => 1, 'chat' => ['id' => -4001, 'type' => 'group']])];
$out = new BotOutgoing('-4001');
$out->text = 'Анна (SkeekS): Привет';
$out->html = 'Анна (SkeekS):<br><div>Привет <b>всем</b> &amp; <a href="https://site.ru/?a=1&amp;b=2" class="x">сайт</a>&nbsp;<span style="c">1 < 2</span><script>x</script></div><div>Вторая</div>';
$out->replyToMessageId = '301';
$out->buttons = [[['text' => 'Открыть', 'url' => 'https://site.ru/~kp/abc']], [['text' => 'Отписаться', 'callback' => 'unsub']]];
tgExpect($driver->send($out) === '501', 'A send gives the message id.');
$body = $params($requests[0]);
tgExpect($method($requests[0]) === 'sendMessage' && $body['chat_id'] === '-4001' && $body['parse_mode'] === 'HTML'
    && $body['text'] === "Анна (SkeekS):\nПривет <b>всем</b> &amp; <a href=\"https://site.ru/?a=1&amp;b=2\">сайт</a> 1 &lt; 2\nВторая"
    && $body['reply_parameters'] === ['message_id' => 301, 'allow_sending_without_reply' => true] && !isset($body['disable_notification'])
    && $body['reply_markup'] === ['inline_keyboard' => [[['text' => 'Открыть', 'url' => 'https://site.ru/~kp/abc']], [['text' => 'Отписаться', 'callback_data' => 'unsub']]]],
    'The message: escaped HTML of allowed tags, lines instead of blocks, the reply, url and callback buttons.');
tgExpect(TelegramHtml::convert("<p>Один</p> <p>Два<br></p>\n<ul><li>пункт</li></ul><pre>  код\n  ещё</pre>") === "Один\nДва\n• пункт\n<pre>  код\n  ещё</pre>", 'Paragraphs, lists and code.');

$requests = [];
$responses = [$ok(['message_id' => 502, 'date' => 1, 'chat' => ['id' => 5507027, 'type' => 'private']])];
$share = new BotOutgoing('5507027');
$share->text = 'Поделитесь номером';
$share->silent = true;
$share->buttons = [[['text' => 'Поделиться номером', 'contact' => true]]];
$driver->send($share);
$body = $params($requests[0]);
tgExpect($body['reply_markup'] === ['keyboard' => [[['text' => 'Поделиться номером', 'request_contact' => true]]], 'resize_keyboard' => true, 'one_time_keyboard' => true]
    && $body['disable_notification'] === true && !isset($body['parse_mode']), '"Поделиться номером" is a reply keyboard; a silent plain message.');

// Files: a picture as a photo, anything else as a document; multipart, nested values as JSON.
$png = tempnam(sys_get_temp_dir(), 'png');
file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
$pdf = tempnam(sys_get_temp_dir(), 'pdf');
file_put_contents($pdf, '%PDF-1.4 test');
$requests = [];
$responses = [$ok(['message_id' => 503, 'date' => 1, 'chat' => ['id' => 5507027, 'type' => 'private']]), $ok(['message_id' => 504, 'date' => 1, 'chat' => ['id' => 5507027, 'type' => 'private']])];
$picture = new BotOutgoing('5507027');
$picture->file = SendFile::path($png, 'макет.png', 'image/png');
$picture->replyToMessageId = '15';
$file = new BotOutgoing('5507027');
$file->file = SendFile::path($pdf, 'КП №7.pdf', 'application/pdf');
tgExpect($driver->send($picture) === '503' && $driver->send($file) === '504', 'Files are sent.');
tgExpect($method($requests[0]) === 'sendPhoto' && $requests[0]['body']['photo'] instanceof CURLFile && $requests[0]['body']['reply_parameters'] === '{"message_id":15,"allow_sending_without_reply":true}'
    && $method($requests[1]) === 'sendDocument' && $requests[1]['body']['document']->getPostFilename() === 'КП №7.pdf' && $requests[1]['body']['document']->getMimeType() === 'application/pdf'
    && !isset($requests[1]['body']['caption']), 'A PNG goes as a photo, a PDF as a document with its name; multipart values are JSON.');

// A video plays in the chat, its text goes under it; a text over the caption limit is BotSend's to split off.
$requests = [];
$responses = [$ok(['message_id' => 505, 'date' => 1, 'chat' => ['id' => -100, 'type' => 'channel']])];
$video = new BotOutgoing('-100');
$video->file = SendFile::path($pdf, 'ролик.mp4', 'video/mp4');
$video->text = 'Новость';
tgExpect($driver->captionLimit() === 1024 && $driver->send($video) === '505' && $method($requests[0]) === 'sendVideo'
    && $requests[0]['body']['video'] instanceof CURLFile && $requests[0]['body']['caption'] === 'Новость' && $requests[0]['body']['supports_streaming'] === 'true',
    'An MP4 goes as a video with a caption.');
unlink($png);
unlink($pdf);

// Refusals: 429 waits for retry_after, 403 blocked, 400 refused, migration, 5xx unknown.
$fail = static function (array $response) use ($driver, &$responses) {
    $responses = [$response];
    $m = new BotOutgoing('5507027');
    $m->text = 'x';
    try {
        $driver->send($m);
    } catch (\Throwable $e) {
        return $e;
    }
    return null;
};
$e = $fail($error(429, 'Too Many Requests: retry after 17', ['retry_after' => 17]));
tgExpect($e instanceof BotException && $e->retryAfter === 17, 'Too many requests: wait retry_after, nothing sent.');
$e = $fail($error(403, 'Forbidden: bot was blocked by the user'));
tgExpect($e instanceof BotException && $e->blocked && strpos($e->getMessage(), 'bot was blocked') !== false, 'A blocked bot.');
$e = $fail($error(400, 'Bad Request: chat not found'));
tgExpect($e instanceof BotException && !$e->blocked && $e->retryAfter === null, 'A bad request is a refusal.');
$e = $fail($error(400, 'Bad Request: group chat was upgraded to a supergroup chat', ['migrate_to_chat_id' => -1004001]));
tgExpect($e instanceof BotException && strpos($e->getMessage(), '-1004001') !== false, 'A migrated group tells its new id.');
$e = $fail($error(502, 'Bad Gateway'));
tgExpect($e !== null && !$e instanceof BotException, 'A server error leaves the outcome unknown.');
$e = $fail(['status' => 502, 'body' => '<html>Bad Gateway</html>']);
tgExpect($e !== null && !$e instanceof BotException, 'A proxy error page leaves the outcome unknown.');

// Webhook with the secret and the update types; a recent delivery error is reported.
$requests = [];
$driver->setWebhook('https://skeeks.com/~comm-bot/5', 'S3cret_secret-value');
tgExpect($method($requests[0]) === 'setWebhook' && $params($requests[0]) === ['url' => 'https://skeeks.com/~comm-bot/5', 'secret_token' => 'S3cret_secret-value',
    'allowed_updates' => TelegramDriver::UPDATE_TYPES, 'drop_pending_updates' => false], 'The webhook gets the secret and asks for chat_member too.');
$responses = [$ok(['url' => 'https://skeeks.com/~comm-bot/5', 'has_custom_certificate' => false, 'pending_update_count' => 3, 'last_error_date' => time() - 60, 'last_error_message' => 'Wrong response from the webhook: 500 Internal Server Error'])];
$hook = $driver->getWebhook();
tgExpect($hook['url'] === 'https://skeeks.com/~comm-bot/5' && strpos($hook['error'], '500 Internal Server Error') !== false && strpos($hook['error'], 'ждут доставки: 3') !== false, 'A recent error is news.');
$responses = [$ok(['url' => 'https://skeeks.com/~comm-bot/5', 'has_custom_certificate' => false, 'pending_update_count' => 0, 'last_error_date' => time() - 60, 'last_error_message' => 'SSL error {certificate verify failed}'])];
tgExpect($driver->getWebhook()['error'] === null, 'A fixed error with nothing waiting is no news.');
$responses = [$ok(['url' => '', 'has_custom_certificate' => false, 'pending_update_count' => 0, 'last_error_date' => time() - 5 * 86400, 'last_error_message' => 'old'])];
tgExpect($driver->getWebhook() === ['url' => null, 'error' => null, 'allowedUpdates' => null], 'No webhook, an old error forgotten.');
// A webhook set before the bot asked for reactions is set again.
tgExpect($driver->webhookOutdated(['allowedUpdates' => ['message', 'chat_member']]) && !$driver->webhookOutdated(['allowedUpdates' => TelegramDriver::UPDATE_TYPES])
    && !$driver->webhookOutdated(['allowedUpdates' => null]), 'A webhook without the new update types is outdated.');
$requests = [];
$driver->deleteWebhook();
tgExpect($method($requests[0]) === 'deleteWebhook' && $params($requests[0]) === ['drop_pending_updates' => false], 'The webhook is removed, updates kept.');

// Poll: offset = last update_id + 1; an empty poll keeps the cursor; a webhook makes polling a refusal.
$requests = [];
$responses = [$ok([$private, $group])];
$poll = $driver->poll(null, 90);
$body = $params($requests[0]);
tgExpect(count($poll->updates) === 2 && $poll->cursor === '900003' && !isset($body['offset']) && $body['timeout'] === 50 && $body['allowed_updates'] === TelegramDriver::UPDATE_TYPES
    && $requests[0]['options']['timeout'] === 70, 'A first poll: no offset, at most 50 seconds, the next offset after the last update.');
$responses = [$ok([])];
tgExpect($driver->poll('900003', 20)->cursor === '900003' && $params($requests[1])['offset'] === 900003, 'An empty poll keeps the cursor.');
$responses = [$error(409, "Conflict: can't use getUpdates method while webhook is active; use deleteWebhook to delete the webhook first")];
try {
    $driver->poll('900003', 20);
    tgExpect(false, 'Polling with a webhook must be refused.');
} catch (BotException $e) {
}

// Files of messages: getFile, then the file server; more than 20 MB is refused before downloading.
$requests = [];
$responses = [$ok(['file_id' => 'BQAD-doc', 'file_unique_id' => 'd1', 'file_size' => 13, 'file_path' => 'documents/file_7.pdf']),
    ['status' => 200, 'body' => '', 'file' => 'содержимое', 'headers' => ['Content-Type' => 'application/octet-stream']]];
$downloaded = $driver->downloadFile('BQAD-doc');
tgExpect(file_get_contents($downloaded['path']) === 'содержимое' && $downloaded['type'] === 'application/pdf'
    && $requests[1]['url'] === 'https://api.telegram.org/file/bot'.$token.'/documents/file_7.pdf' && $requests[1]['method'] === 'GET'
    && $requests[1]['options']['maxBytes'] === 20 * 1024 * 1024, 'A file comes from the file server by its path, its type by the extension.');
unlink($downloaded['path']);
$responses = [$ok(['file_id' => 'big', 'file_unique_id' => 'b', 'file_size' => 30 * 1024 * 1024, 'file_path' => 'videos/file_1.mp4'])];
try {
    $driver->downloadFile('big');
    tgExpect(false, 'A file over 20 MB must be refused.');
} catch (BotException $e) {
    tgExpect(count($requests) === 3, 'Nothing is downloaded over 20 MB.');
}
$responses = [$error(400, 'Bad Request: file is too big')];
try {
    $driver->downloadFile('huge');
    tgExpect(false, 'A refused file must be a BotException.');
} catch (BotException $e) {
}

// The chat and its people: a group's photo and title, the photo of a private chat's person, administrators.
$responses = [$ok(['id' => -1001234567890, 'type' => 'supergroup', 'title' => 'Компания / site.ru', 'photo' => ['small_file_id' => 's', 'small_file_unique_id' => 'su', 'big_file_id' => 'AQAD-big', 'big_file_unique_id' => 'bu'], 'accent_color_id' => 1, 'max_reaction_count' => 11, 'accepted_gift_types' => []])];
tgExpect($driver->chatInfo('-1001234567890') === ['title' => 'Компания / site.ru', 'photo' => 'AQAD-big', 'userId' => null], 'A group: its title and photo.');
$responses = [$ok(['id' => 5507027, 'type' => 'private', 'first_name' => 'Александр', 'accent_color_id' => 1, 'max_reaction_count' => 11, 'accepted_gift_types' => []])];
tgExpect($driver->chatInfo('5507027') === ['title' => null, 'photo' => null, 'userId' => '5507027'], 'A private chat without a photo.');
$requests = [];
$responses = [
    $ok([['status' => 'creator', 'user' => ['id' => 7, 'is_bot' => false, 'first_name' => 'Анна'], 'is_anonymous' => false],
        ['status' => 'administrator', 'user' => ['id' => 7000000001, 'is_bot' => true, 'first_name' => 'SkeekS'], 'can_be_edited' => false],
        ['status' => 'administrator', 'user' => ['id' => 9, 'is_bot' => false, 'first_name' => 'Иван'], 'can_be_edited' => true]]),
    $ok(['total_count' => 2, 'photos' => [[['file_id' => 'p-small', 'file_unique_id' => '1', 'width' => 160, 'height' => 160], ['file_id' => 'p-big', 'file_unique_id' => '2', 'width' => 640, 'height' => 640]]]]),
    $ok(['total_count' => 0, 'photos' => []]),
];
$members = $driver->members('-1001234567890');
tgExpect(count($members) === 3 && $members[0]['user']->role === 'creator' && $members[0]['photo'] === 'p-big' && $members[1]['photo'] === null && $members[1]['user']->isBot
    && $members[2]['user']->role === 'admin' && $members[2]['photo'] === null && count($requests) === 3, 'Administrators with roles and photos; no photo asked for a bot.');

// Reactions: a person's whole new set; custom emoji are skipped; the bot sets one reaction or none.
[$reaction] = $events(['update_id' => 20, 'message_reaction' => ['chat' => $chat, 'message_id' => 301, 'user' => ['id' => 7, 'is_bot' => false, 'first_name' => 'Анна'], 'date' => 1792832100,
    'old_reaction' => [], 'new_reaction' => [['type' => 'emoji', 'emoji' => '👍'], ['type' => 'custom_emoji', 'custom_emoji_id' => '5'], ['type' => 'emoji', 'emoji' => '🔥']]]]);
tgExpect($reaction->type === 'reaction' && $reaction->messageId === '301' && $reaction->sender->id === '7' && $reaction->reactions === ['👍', '🔥'],
    'A reaction event carries who and which emoji.');
[$anonymous] = $events(['update_id' => 21, 'message_reaction' => ['chat' => $chat, 'message_id' => 301, 'actor_chat' => ['id' => -1009, 'type' => 'channel', 'title' => 'Канал'], 'date' => 1,
    'old_reaction' => [['type' => 'emoji', 'emoji' => '👍']], 'new_reaction' => []]]);
tgExpect($anonymous->sender && $anonymous->sender->id === '-1009' && $anonymous->reactions === [], 'A reaction on behalf of a chat; an empty set removes.');
$requests = [];
$responses = [$ok(true), $ok(true)];
$driver->react('-100123', '301', '👍');
$driver->react('-100123', '301', null);
tgExpect($method($requests[0]) === 'setMessageReaction' && $params($requests[0]) === ['chat_id' => '-100123', 'message_id' => 301, 'reaction' => [['type' => 'emoji', 'emoji' => '👍']]]
    && $params($requests[1])['reaction'] === [], 'The bot sets its reaction and removes it.');
tgExpect(in_array('message_reaction', TelegramDriver::UPDATE_TYPES, true) && in_array('👍', $driver->reactionChoices(), true), 'The bot asks for reactions and offers a choice.');

// A pressed button is answered; the start link.
$requests = [];
$driver->answerCallback('4382bfdwdsb323b2d9');
tgExpect($method($requests[0]) === 'answerCallbackQuery' && $params($requests[0]) === ['callback_query_id' => '4382bfdwdsb323b2d9'], 'A press is answered even without a text.');
tgExpect($driver->startLink('Ab_9-key') === 'https://t.me/skeeks_test_bot?start=Ab_9-key' && $driver->startLink(str_repeat('a', 65)) === null
    && $driver->startLink('ключ') === null, 'The start link: up to 64 characters A-Z, a-z, 0-9, _ and -.');

// Another API address and a proxy are settings.
$requests = [];
$other = new TelegramDriver(['token' => 't', 'apiUrl' => 'https://tg-api.example/', 'transport' => $transport]);
$responses = [$ok(['id' => 1, 'is_bot' => true, 'first_name' => 'B'])];
$other->getMe();
tgExpect($requests[0]['url'] === 'https://tg-api.example/bott/getMe', 'The API address is a setting.');

echo "telegram: OK\n";
