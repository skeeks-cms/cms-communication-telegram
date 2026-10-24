<?php
/**
 * Live check of a NEW test bot on a local application, which never receives
 * bots (communication.botReceive = false): polls getUpdates of one bot
 * connection for a while and stores the updates like the poll job does; the
 * site's worker applies them (comm.bot.apply).
 *
 *   TG_LIVE=1 TG_CONNECTION_ID=… [TG_SECONDS=120] php tests/telegram-live-poll.php
 *
 * Refuses a bot with a webhook: that is a working bot whose updates belong
 * to its site. Never sends, never sets a webhook. The token is the stored
 * one of the connection and is never printed.
 */
if (getenv('TG_LIVE') !== '1' || (int)getenv('TG_CONNECTION_ID') <= 0) {
    throw new RuntimeException('Set TG_LIVE=1 and TG_CONNECTION_ID.');
}
define('ROOT_DIR', getenv('TEST_APP_ROOT') ?: '/app');
define('YII_ENV', 'dev');
define('YII_DEBUG', true);
require ROOT_DIR.'/vendor/skeeks/cms/bootstrap.php';
$config = new Yiisoft\Config\Config(new Yiisoft\Config\ConfigPaths(ROOT_DIR, 'config'), null, [Yiisoft\Config\Modifier\RecursiveMerge::groups('web', 'web-'.ENV, 'params', 'params-web-'.ENV)], 'params-web-'.ENV);
$c = $config->get($config->has('web-'.ENV) ? 'web-'.ENV : 'web');
$c['components']['request']['scriptFile'] = ROOT_DIR.'/frontend/web/index.php';
$c['components']['request']['scriptUrl'] = '/index.php';
$c['components']['request']['hostInfo'] = 'http://localhost';
$c['components']['user']['enableSession'] = false;
new yii\web\Application($c);
Yii::$app->errorHandler->unregister();

use skeeks\cms\communication\bot\BotUpdates;
use skeeks\cms\communication\bot\Bots;
use skeeks\cms\communication\bot\MessengerDriver;
use skeeks\cms\communication\models\CmsCommConnection;
use skeeks\cms\communication\telegram\TelegramDriver;

$connection = CmsCommConnection::findOne((int)getenv('TG_CONNECTION_ID'));
if (!$connection || !Bots::isBot($connection)) {
    throw new RuntimeException('No bot connection #'.(int)getenv('TG_CONNECTION_ID'));
}
$driver = Bots::driver($connection);
if (!$driver instanceof TelegramDriver || $driver->mode !== MessengerDriver::MODE_POLL) {
    throw new RuntimeException('The connection must be a Telegram bot in the poll mode.');
}
if (Yii::$app->communication->botReceive !== false) {
    throw new RuntimeException('Only for a stand with botReceive = false: a receiving site polls by itself.');
}
$me = $driver->getMe();
echo "Bot: {$me->name} @{$me->username} ({$me->id})\n";
foreach ($driver->describeBot() as $label => $text) {
    echo "  {$label}: {$text}\n";
}
$webhook = $driver->getWebhook();
if ($webhook['url'] !== null) {
    throw new RuntimeException('The bot has a webhook: its updates belong to that site, not to a stand.');
}

$until = time() + max(10, (int)(getenv('TG_SECONDS') ?: 120));
$total = 0;
while (time() < $until) {
    $result = $driver->poll(BotUpdates::cursor($connection), min(20, max(1, $until - time())));
    $counts = BotUpdates::store($connection, $driver, $result->updates, $result->cursor);
    $total += $counts['stored'];
    if ($result->updates) {
        $types = array_map(static fn($u) => $driver->updateType($u), $result->updates);
        echo date('H:i:s')." stored {$counts['stored']}, repeated {$counts['repeated']}, ignored {$counts['ignored']}: ".implode(', ', $types).", cursor {$result->cursor}\n";
    }
}
echo "Done: {$total} updates stored; the worker applies them (comm.bot.apply).\n";
