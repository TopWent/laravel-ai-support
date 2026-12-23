<?php

namespace App\Refunds;

interface PaymentGateway
{
    public function refund(string $idempotencyKey, string $orderNumber, int $amountCents): string;
}
