<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

final class BusinessNotificationMail extends Notification
{
    public function __construct(
        private readonly string $title,
        private readonly string $summary,
        private readonly string $url,
        private readonly ?string $scheduledAt,
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $subject = preg_replace('/[\p{Cc}\p{Zl}\p{Zp}]+/u', ' ', $this->title) ?? $this->title;
        $message = (new MailMessage)->subject('【Certify LMS】'.$subject)->greeting($this->title)->line($this->summary);
        if ($this->scheduledAt !== null) {
            $message->line('面談日時：'.$this->scheduledAt);
        }

        $message->action('Certify LMSで確認する', $this->url);
        $template = $message->markdown;
        $renderer = app(Markdown::class);

        return $message->view([
            'html' => fn (array $data) => $renderer->render($template, array_replace($data, [
                'greeting' => $this->literalMarkdown($data['greeting']),
                'introLines' => array_map($this->literalMarkdown(...), $data['introLines']),
            ])),
            'text' => fn (array $data) => $renderer->renderText($template, $data),
        ]);
    }

    private function literalMarkdown(string $line): HtmlString
    {
        // CommonMark decodes character references as text after it recognizes Markdown syntax.
        // Encode the ampersand as well so the input cannot introduce its own character references.
        return new HtmlString(preg_replace_callback('/[[:punct:]\r\n\t]/', static fn (array $match) => '&#'.ord($match[0]).';', $line));
    }
}
