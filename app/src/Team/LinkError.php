<?php

declare(strict_types=1);

namespace Tokenlore\Team;

use Tokenlore\Http\ErrorCode;
use Tokenlore\Http\Response;

// An invitation cannot be created, checked, redeemed, sent again, withdrawn or removed.
// Handlers: GONE 404 (publicly always the same message, also for unknown links), EMAIL_TAKEN 409, UNKNOWN 404,
// NOT_OPEN 409, STILL_OPEN 409, INVITE_OPEN 409 with id (of the open invitation).
final class LinkError extends \RuntimeException
{
    /** Link unknown, expired, redeemed, withdrawn or replaced by "Erneut senden". */
    public const GONE = 'gone';
    /** The invited address is now attached to an account; the invitation is no longer valid afterwards. */
    public const EMAIL_TAKEN = 'email_taken';
    /** Management: no invitation with this ID. */
    public const UNKNOWN = 'unknown';
    /** Withdraw: the invitation is already no longer valid. */
    public const NOT_OPEN = 'not_open';
    /** Removing: the invitation is valid (still, or again after "Erneut senden"). */
    public const STILL_OPEN = 'still_open';
    /** Invite: there is already an open invitation for this address ("Erneut senden" there). */
    public const INVITE_OPEN = 'invite_open';

    /** Reason => code of the API response (Http\ErrorCode). */
    private const CODES = [
        self::GONE => 'link_gone',
        self::EMAIL_TAKEN => 'invite_email_taken',
        self::UNKNOWN => 'link_not_found',
        self::NOT_OPEN => 'link_not_open',
        self::STILL_OPEN => 'link_still_open',
        self::INVITE_OPEN => 'invite_open',
    ];

    /** @param int|null $linkId for INVITE_OPEN: ID of the open invitation */
    public function __construct(public readonly string $reason, public readonly ?int $linkId = null)
    {
        parent::__construct(ErrorCode::message(self::CODES[$reason]));
    }

    /**
     * API error response for this error; with id for INVITE_OPEN.
     *
     * @param array<string, mixed> $extra additional fields, such as path
     */
    public function response(int $status, array $extra = []): Response
    {
        return ErrorCode::response($status, self::CODES[$this->reason], $extra + ($this->linkId === null ? [] : ['id' => $this->linkId]));
    }
}
