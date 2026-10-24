<?php
/**
 * @link https://cms.skeeks.com/
 * @copyright Copyright (c) 2010 SkeekS
 * @license https://cms.skeeks.com/license/
 */

namespace skeeks\cms\communication\telegram;

/**
 * The Telegram Bot API answered `ok: false`. `status` is `error_code` (an
 * HTTP code), the message is `description` without the token; `retryAfter`
 * and `migrateToChatId` come from `parameters`.
 */
class TelegramApiException extends \RuntimeException
{
    public int $status;
    public ?int $retryAfter;
    /** The group became a supergroup with this id. */
    public ?string $migrateToChatId;

    public function __construct(int $status, string $message, ?int $retryAfter = null, ?string $migrateToChatId = null)
    {
        parent::__construct($message !== '' ? $message : 'Ошибка Telegram Bot API: '.$status);
        $this->status = $status;
        $this->retryAfter = $retryAfter;
        $this->migrateToChatId = $migrateToChatId;
    }
}
