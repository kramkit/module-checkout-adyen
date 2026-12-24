<?php
declare(strict_types=1);

namespace KramKit\CheckoutAdyen\Model;

/** Values for an Adyen-hosted 3D Secure POST. Never append them to a URL. */
class CardChallenge
{
    public function __construct(
        public readonly string $url,
        public readonly string $md,
        public readonly string $paReq
    ) {
    }
}
