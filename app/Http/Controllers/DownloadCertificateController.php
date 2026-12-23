<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Certificate;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class DownloadCertificateController extends Controller
{
    private const MISSING_PDF = '修了証PDFが見つかりませんでした。';

    public function __invoke(Request $request, Certificate $certificate): Response
    {
        $this->authorize('download', $certificate);

        try {
            $contents = $this->readPdf($certificate->pdf_path);
        } catch (Throwable $exception) {
            rescue(fn () => report($exception), report: false);
            abort(500);
        }

        if ($contents === null) {
            return $request->expectsJson()
                ? response()->json(['message' => self::MISSING_PDF], 404)
                : response()->view('errors.certificate-pdf-not-found', ['message' => self::MISSING_PDF], 404);
        }

        $fallback = 'certificate-'.$certificate->id.'.pdf';
        $qualification = $this->filenamePart($certificate->certification?->name);
        $recipient = $this->filenamePart($certificate->user()->withTrashed()->first()?->name);
        $filename = $qualification !== '' && $recipient !== ''
            ? "修了証_{$qualification}_{$recipient}.pdf"
            : $fallback;

        return response($contents, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, $filename, $fallback),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function filenamePart(?string $value): string
    {
        $clean = preg_replace('~[\p{Z}\p{C}/\x{005C}:*?"<>|]+~u', '', $value ?? '') ?? '';

        // Reserve bytes for the prefix, separators and .pdf without splitting a UTF-8 character.
        return trim(mb_strcut($clean, 0, 110, 'UTF-8'), '.');
    }

    private function readPdf(string $path): ?string
    {
        $disk = Storage::disk('private');
        if (! $disk->fileExists($path)) {
            return null;
        }

        try {
            $contents = $disk->get($path);
            if ($contents !== null) {
                return $contents;
            }

            $failure = new RuntimeException('Could not read the stored certificate PDF.');
        } catch (Throwable $exception) {
            $failure = $exception;
        }

        if (! $disk->fileExists($path)) {
            return null;
        }

        throw $failure;
    }
}
