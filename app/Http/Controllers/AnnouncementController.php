<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Announcement\StoreRequest;
use App\Models\Announcement;
use App\Services\AnnouncementRecipients;
use App\Services\AnnouncementSubmissionToken;
use App\Services\NotificationFailureLog;
use App\UseCases\Announcement\IndexAction;
use App\UseCases\Announcement\StoreAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class AnnouncementController extends Controller
{
    public function index(IndexAction $action): View
    {
        return view('announcement.management.index', ['announcements' => $action()]);
    }

    public function create(Request $request, AnnouncementRecipients $targets): View
    {
        $certifications = $targets->certifications()->orderBy('name')->orderBy('id')->get(['id', 'name']);
        $students = $targets->students()->orderBy('name')->orderBy('id')->get(['id', 'name', 'email']);

        foreach (['target_certification_id' => $certifications, 'target_user_id' => $students] as $field => $options) {
            $oldId = $request->old($field);
            if ($oldId !== null && ! $options->containsStrict('id', $oldId)) {
                $request->session()->forget('_old_input.'.$field);
            }
        }

        return view('announcement.management.create', [
            'certifications' => $certifications,
            'students' => $students,
            'submissionToken' => AnnouncementSubmissionToken::issue($request->user()),
        ]);
    }

    public function store(StoreRequest $request, StoreAction $action): RedirectResponse
    {
        $actor = $request->user();
        $data = $request->validated();
        $data['submission_token'] = AnnouncementSubmissionToken::uuid($actor, $data['submission_token']);

        try {
            $result = $action($actor, $data);
        } catch (ValidationException $failure) {
            throw $request->forResponse($failure);
        } catch (HttpExceptionInterface $failure) {
            throw $failure;
        } catch (Throwable $failure) {
            NotificationFailureLog::warning('Announcement registration failed', $failure, ['actor_id' => $actor->id]);

            return $request->backToForm()->with('error', 'お知らせの配信に失敗しました。時間をおいて再度お試しください。');
        }

        $redirect = redirect()->route('admin.announcements.show', $result['announcement']);
        if (! $result['created']) {
            return $redirect;
        }

        return $result['mailFailed']
            ? $redirect->with('warning', 'お知らせを配信しましたが、送信できなかったメールがあります。')
            : $redirect->with('success', 'お知らせを配信しました。');
    }

    public function show(string $announcement): View
    {
        abort_unless(Str::isUlid($announcement), 404);

        return view('announcement.management.show', ['announcement' => Announcement::query()->findOrFail($announcement)]);
    }
}
