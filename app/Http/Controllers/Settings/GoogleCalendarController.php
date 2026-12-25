<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Services\GoogleCalendarException;
use App\Services\GoogleCalendarService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class GoogleCalendarController extends Controller
{
    public function connect(Request $request, GoogleCalendarService $calendar): RedirectResponse
    {
        try {
            return redirect()->away($calendar->authorizationUrl($request->user(), $request->session()));
        } catch (GoogleCalendarException $failure) {
            return $this->settings()->with('error', $failure->getMessage());
        }
    }

    public function callback(Request $request, GoogleCalendarService $calendar): RedirectResponse
    {
        try {
            $calendar->connect($request->user(), $request->session(), $request->query());
        } catch (GoogleCalendarException $failure) {
            return $this->settings()->with('error', $failure->getMessage());
        }

        return $this->settings()->with('success', 'Googleカレンダーとの連携が完了しました。');
    }

    public function destroy(Request $request, GoogleCalendarService $calendar): RedirectResponse
    {
        try {
            $calendar->disconnect($request->user(), $request->session());
        } catch (GoogleCalendarException $failure) {
            return $this->settings()->with('error', $failure->getMessage());
        }

        return $this->settings()->with('success', 'Googleカレンダーの連携を解除しました。');
    }

    private function settings(): RedirectResponse
    {
        return redirect()->route('settings.availability.index');
    }
}
