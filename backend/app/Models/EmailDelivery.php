<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Email Delivery Status Model
 *
 * Tracks the delivery status of emails sent through the system.
 * Supports SMTP delivery with tracking, retry, and reconciliation.
 */
class EmailDelivery extends Model
{
    use HasFactory;

    protected $table = 'email_deliveries';

    protected $primaryKey = 'email_delivery_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'email_delivery_id',
        'subscriber_id',
        'email',
        'subject',
        'body',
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
        'subscriber_id' => 'string',
        'attempts' => 'integer',
        'max_attempts' => 'integer',
        'sent_at' => 'datetime',
        'delivered_at' => 'datetime',
        'template_id' => 'string',
    ];

    /**
     * The subscriber associated with the email delivery.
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
            'bounced' => 'warning',
            'rejected' => 'danger',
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
     * @param  string  $email  The recipient email address
     * @param  string  $subject  The email subject
     * @param  string  $body  The email body content
     * @param  string|null  $batchId  Optional batch ID for grouping
     */
    public static function queue(string $email, string $subject, string $body, ?string $batchId = null): EmailDelivery
    {
        return static::create([
            'email_delivery_id' => (string) uniqid('eml_', true),
            'email' => $email,
            'subject' => $subject,
            'body' => $body,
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
     * Mark as bounced.
     *
     * @param  string  $errorMessage  The bounce error message
     */
    public function markAsBounced(string $errorMessage): static
    {
        $this->update([
            'status' => 'bounced',
            'error_message' => $errorMessage,
        ]);

        return $this;
    }

    /**
     * Mark as rejected.
     *
     * @param  string  $errorMessage  The rejection error message
     */
    public function markAsRejected(string $errorMessage): static
    {
        $this->update([
            'status' => 'rejected',
            'error_message' => $errorMessage,
        ]);

        return $this;
    }

    /**
     * Get retry wait time in seconds based on attempt number.
     */
    public function getRetryWaitSeconds(): int
    {
        // Exponential backoff: 60s, 120s, 240s
        return 60 * pow(2, $this->attempts);
    }
}
