<?php

declare(strict_types=1);

namespace Capell\AiSpendCaps\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class AiSpendWarningNotification extends Notification
{
    public function __construct(
        private readonly float $spend,
        private readonly float $budget,
        private readonly int $percent,
        private readonly string $currency,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject((string) __('capell-ai-orchestrator::spend-caps.warning_subject', ['percent' => $this->percent]))
            ->line((string) __('capell-ai-orchestrator::spend-caps.warning_body', [
                'spend' => number_format($this->spend, 2),
                'budget' => number_format($this->budget, 2),
                'currency' => $this->currency,
                'percent' => $this->percent,
            ]))
            ->line((string) __('capell-ai-orchestrator::spend-caps.warning_next_step'));
    }
}
