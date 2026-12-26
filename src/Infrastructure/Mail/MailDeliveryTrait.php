<?php

declare(strict_types=1);

namespace ValeApp\Infrastructure\Mail;

use ValeApp\Domain\Mail\ValueObject\MailMessage;

/**
 * Delivery helpers shared by the mail drivers.
 */
trait MailDeliveryTrait
{
    /**
     * Sends messages one by one. A single rejected recipient must not abort
     * the batch: the caller would retry it from the start and mail everybody
     * before the bad address again. Throws only when nothing was delivered.
     *
     * @param MailMessage[]               $messages
     * @param callable(MailMessage): void $send
     */
    private function sendEach(array $messages, callable $send): void
    {
        $failures = 0;
        $first    = null;
        foreach ($messages as $message) {
            try {
                $send($message);
            } catch (\Throwable $e) {
                $failures++;
                $first ??= $e;
            }
        }

        if ($first === null) {
            return;
        }
        if ($failures === count($messages)) {
            throw $first;
        }
        error_log(sprintf('[Mail] %d of %d messages failed: %s', $failures, count($messages), $first->getMessage()));
    }

    /**
     * Builds `Name <address>`. Names with RFC 5322 specials ("Acme, Inc.") are
     * quoted, otherwise the comma would split the header into two senders.
     */
    private function formatAddress(string $name, string $address): string
    {
        $name    = $this->stripLineBreaks($name);
        $address = $this->stripLineBreaks($address);

        if (preg_match('/[()<>\[\]:;@\\\\,."]/', $name) === 1) {
            $name = '"' . addcslashes($name, '"\\') . '"';
        }

        return $name . ' <' . $address . '>';
    }

    private function stripLineBreaks(string $value): string
    {
        return str_replace(["\r", "\n", "\0"], '', $value);
    }
}
