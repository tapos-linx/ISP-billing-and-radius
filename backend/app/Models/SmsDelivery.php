<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Phase 2: SMS Delivery Status Model
 *
 * Tracks the delivery status of SMS messages sent through the system.
 * Supports multiple gateways (HTTP, Twilio, local/sms driver).
 *
 * @version 1.0
 */
class SmsDelivery extends Model
{
    use HasFactory;

    protected $table = 'sms_deliveries';

    protected $primaryKey = 'sms_delivery_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'sms_delivery_id',
        'subscriber_id',
        'gateway',
        'phone_number',
        'message',
        'status',
        'gateway_message_id',
        'attempts',
        'max_attempts',
        'sent_at',
        'delivered_at',
        'error_message',
        'batch_id',
        'template_id',
    ];

    protected $casts = [
        'subscriber_id' => 'integer',
        'attempts' => 'integer',
        'max_attempts' => 'integer',
        'sent_at' => 'datetime',
        'delivered_at' => 'datetime',
        'template_id' => 'string',
    ];

    /**
     * The subscriber associated with the SMS delivery.
     */
    public function subscriber(): BelongsTo
    {
        return $this->belongsTo(Subscriber::class, 'subscriber_id', 'subscriber_id');
    }

    /**
     * Get the current status color for display.
     */
    public function getStatusColorAttribute(): string
    {
        return match ($this->status) {
            'queued' => 'primary',
            'sent' => 'success',
            'delivered' => 'success',
            'failed' => 'danger',
            'expired' => 'secondary',
            default => 'secondary',
        };
    }

    /**
     * Check if the delivery has reached max attempts.
     */
    public function isMaxAttemptsReached(): bool
    {
        return $this->attempts >= $this->max_attempts;
    }

    /**
     * Mark as queued for sending.
     *
     * @param  string  $gateway  The SMS gateway to use
     * @param  string  $phoneNumber  The recipient phone number
     * @param  string  $message  The SMS message content
     * @param  string  $batchId  Optional batch ID for grouping
     */
    public static function queue(string $gateway, string $phoneNumber, string $message, ?string $batchId = null): SmsDelivery
    {
        return static::create([
            'sms_delivery_id' => (string) uniqid('sms_', true),
            'gateway' => $gateway,
            'phone_number' => $phoneNumber,
            'message' => $message,
            'status' => 'queued',
            'max_attempts' => 3,
            'batch_id' => $batchId,
            'attempts' => 0,
        ]);
    }

    /**
     * Mark as sent.
     */
    public function markAsSent(): static
    {
        $this->update([
            'status' => 'sent',
            'sent_at' => now(),
        ]);

        return $this;
    }

    /**
     * Mark as delivered.
     */
    public function markAsDelivered(): static
    {
        $this->update([
            'status' => 'delivered',
            'delivered_at' => now(),
        ]);

        return $this;
    }

    /**
     * Mark as failed and schedule retry.
     *
     * @param  string  $errorMessage  The error message
     */
    public function markAsFailed(string $errorMessage): static
    {
        $this->update([
            'status' => 'failed',
            'error_message' => $errorMessage,
            'attempts' => $this->attempts + 1,
        ]);

        return $this;
    }

    /**
     * Get retry wait time in seconds based on attempt number.
     */
    public function getRetryWaitSeconds(): int
    {
        // Exponential backoff: 30s, 60s, 120s
        return 30 * pow(2, $this->attempts);
    }
}
