@props(['status'])
<span class="status {{ $status->value }}">{{ match ($status) {
    App\Enums\RefundStatus::Pending => 'Waiting for review',
    App\Enums\RefundStatus::Approved => 'Approved, being paid',
    App\Enums\RefundStatus::Completed => 'Paid',
    App\Enums\RefundStatus::Rejected => 'Declined',
} }}</span>
