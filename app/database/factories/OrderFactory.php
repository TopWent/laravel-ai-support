<?php

namespace Database\Factories;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * A delivered order with two kettles at $80 and one scale at $45.
 *
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'number' => 'NB-'.fake()->unique()->numberBetween(5000, 9999),
            'status' => OrderStatus::Delivered,
            'placed_at' => now()->subDays(8),
            'delivered_at' => now()->subDays(4),
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(fn (Order $order) => $order->items()->createMany([
            ['sku' => 'KETTLE', 'name' => 'Gooseneck kettle', 'quantity' => 2, 'unit_price_cents' => 8000],
            ['sku' => 'SCALE', 'name' => 'Brew scale', 'quantity' => 1, 'unit_price_cents' => 4500],
        ]));
    }
}
