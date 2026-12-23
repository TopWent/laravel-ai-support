<?php

namespace App\Refunds;

class DemoGateway implements PaymentGateway
{
    public function refund(string $idempotencyKey, string $orderNumber, int $amountCents): string
    {
        return 'demo_'.substr(hash('sha256', $idempotencyKey), 0, 12);
    }
}
