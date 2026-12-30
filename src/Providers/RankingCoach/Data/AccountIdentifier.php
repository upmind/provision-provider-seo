<?php

declare(strict_types=1);

namespace Upmind\ProvisionProviders\Seo\Providers\RankingCoach\Data;

/**
 * Identifies what a service owns in Ranking Coach.
 *
 * A standalone service owns a whole user, and is identified by that user's
 * external_id alone. An addon service (e.g. an ads package) owns a single
 * subscription on a user that another service already owns, so it needs both
 * the user's external_id and the subscription's external_id to be addressable.
 *
 * Only the `username` returned by create() survives into later provision
 * functions, so for an addon both values are encoded into it.
 */
final class AccountIdentifier
{
    private const SEPARATOR = '|';

    public string $userId;

    /**
     * Null for a standalone service, which owns every subscription on the user.
     */
    public ?string $subscriptionId;

    public function __construct(string $userId, ?string $subscriptionId = null)
    {
        $this->userId = $userId;
        $this->subscriptionId = $subscriptionId;
    }

    public static function parse(string $username): self
    {
        [$userId, $subscriptionId] = array_pad(explode(self::SEPARATOR, $username, 2), 2, null);

        return new self((string) $userId, $subscriptionId === '' ? null : $subscriptionId);
    }

    public function isAddon(): bool
    {
        return $this->subscriptionId !== null;
    }

    public function __toString(): string
    {
        return $this->isAddon()
            ? $this->userId . self::SEPARATOR . $this->subscriptionId
            : $this->userId;
    }
}
