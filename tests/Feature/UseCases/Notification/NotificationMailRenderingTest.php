<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Notification;

use App\Enums\NotificationType;
use App\Models\ChatMessage;
use App\Models\Meeting;
use App\Models\QaReply;
use App\Models\User;
use App\Services\NotificationEvent;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Notifications\Channels\MailChannel;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;
use Tests\TestCase;

final class NotificationMailRenderingTest extends TestCase
{
    use RefreshDatabase;

    /** @dataProvider displayNames */
    public function test_m1_mail_renders_the_display_name_as_text_in_both_formats(string $name): void
    {
        config(['app.url' => 'https://lms.example.test']);
        $chat = ChatMessage::factory()->create();
        $recipient = User::factory()->coach()->create();
        $event = new NotificationEvent(NotificationType::ChatMessage, $chat, $name);
        $mail = app(MailChannel::class)->send($recipient, $event->mail())->getOriginalMessage();

        $this->assertIsString($mail->getHtmlBody());
        $this->assertIsString($mail->getTextBody());
        $doc = new DOMDocument;
        $doc->loadHTML('<?xml encoding="UTF-8">'.$mail->getHtmlBody(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($doc);
        $expected = $name.'さんからメッセージが届きました。';

        $this->assertStringContainsString($expected, $doc->textContent);
        $this->assertStringContainsString($expected, $mail->getTextBody());
        $this->assertSame($expected, $event->attributes()['data']['message']);
        $this->assertSame(0, $xpath->query('//*[contains(@href, "outside.example.test") or contains(@src, "outside.example.test")]')->length);
        $this->assertSame(1, $xpath->query('//a[normalize-space(.) = "Certify LMSで確認する"]')->length);
        $this->assertStringContainsString('/chat-rooms/'.$chat->chat_room_id, $mail->getTextBody());
    }

    public static function displayNames(): array
    {
        return [
            'link' => ['[表示名](https://outside.example.test)'],
            'image' => ['![画像](https://outside.example.test)'],
            'html' => ['<b>表示名</b>'],
            'japanese' => ['山田 花子'],
            'punctuation' => ['太郎 & 華子 *名* _呼称_ `文字` \\ !'],
        ];
    }

    public function test_m2_links_use_configured_https_origin_for_all_business_routes(): void
    {
        config(['app.url' => 'https://lms.example.test:8443/platform/']);
        URL::setRequest(Request::create('http://request.example.test/', server: [
            'HTTP_X_FORWARDED_HOST' => 'forwarded.example.test',
            'HTTP_X_FORWARDED_PROTO' => 'http',
        ]));
        $chat = ChatMessage::factory()->create();
        $meeting = Meeting::factory()->create();
        $reply = QaReply::factory()->create();
        $user = User::factory()->student()->create();
        foreach ([
            [NotificationType::ChatMessage, $chat, '/chat-rooms/'.$chat->chat_room_id],
            [NotificationType::MeetingReserved, $meeting, '/meetings/'.$meeting->id],
            [NotificationType::MeetingCanceled, $meeting, '/meetings/'.$meeting->id],
            [NotificationType::QaReply, $reply, '/qa-board/'.$reply->qa_thread_id],
        ] as [$type, $source, $path]) {
            $this->assertSame('https://lms.example.test:8443/platform'.$path, (new NotificationEvent($type, $source, '山田'))->mail()->toMail($user)->actionUrl);
        }
    }

    public function test_m2_invalid_config_does_not_fall_back_to_the_request_host(): void
    {
        config(['app.url' => '/not-an-origin']);
        $meeting = Meeting::factory()->create();
        $this->expectException(InvalidArgumentException::class);
        (new NotificationEvent(NotificationType::MeetingReserved, $meeting, '山田'))->mail();
    }
}
