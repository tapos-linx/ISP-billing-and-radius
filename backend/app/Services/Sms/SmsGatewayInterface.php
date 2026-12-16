<?php

declare(strict_types=1);

namespace App\Services\Sms;

/**
 * Phase 2: SMS Gateway Interface
 *
 * Defines the contract for all SMS gateway drivers.
 * Implementations must handle sending and status reporting.
 *
 * @version 1.0
 */
interface SmsGatewayInterface
{
    /**
     * Send an SMS message.
     *
     * @param  string  $phoneNumber  Recipient phone number
     * @param  string  $message  SMS content
     * @param  string|null  $reference  Optional reference ID for tracking
     * @return array{success: bool, message_id?: string, error?: string}
     */
    public function send(string $phoneNumber, string $message, ?string $reference = null): array;

    /**
     * Check delivery status of a sent message.
     *
     * @param  string  $messageId  The gateway's message ID
     * @return array{status: string, delivered?: bool, error?: string}
     */
    public function status(string $messageId): array;

    /**
     * Get the gateway name identifier.
     */
    public function name(): string;
}
