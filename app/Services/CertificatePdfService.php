<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\Certification\CertificatePdfException;
use App\Models\Certificate;
use Illuminate\Support\Facades\Storage;
use Mpdf\Mpdf;
use Throwable;

class CertificatePdfService
{
    public function store(Certificate $certificate): void
    {
        $path = $certificate->pdf_path;

        try {
            $disk = Storage::disk('private');
            $exists = $disk->exists($path);
        } catch (Throwable $exception) {
            throw new CertificatePdfException(CertificatePdfException::STORAGE_CHECK, $exception);
        }

        if ($exists) {
            throw new CertificatePdfException(CertificatePdfException::COLLISION);
        }

        try {
            $contents = $this->generatePdf($certificate);
        } catch (Throwable $exception) {
            throw new CertificatePdfException(CertificatePdfException::GENERATION, $exception);
        }

        try {
            $written = $disk->put($path, $contents);
        } catch (Throwable $exception) {
            throw new CertificatePdfException(CertificatePdfException::STORAGE_WRITE, $exception);
        }

        if (! $written) {
            throw new CertificatePdfException(CertificatePdfException::STORAGE_WRITE);
        }
    }

    public function delete(string $path): void
    {
        try {
            $disk = Storage::disk('private');

            if (! $disk->fileExists($path)) {
                return;
            }

            $deleted = $disk->delete($path);
        } catch (Throwable $exception) {
            throw new CertificatePdfException(CertificatePdfException::DELETION, $exception);
        }

        if (! $deleted) {
            throw new CertificatePdfException(CertificatePdfException::DELETION);
        }
    }

    protected function generatePdf(Certificate $certificate): string
    {
        $certificate->loadMissing(['user', 'certification']);
        $html = view('certificates.pdf', ['certificate' => $certificate])->render();

        $pdf = new Mpdf([
            'mode' => 'UTF-8',
            'format' => 'A4',
            'orientation' => 'P',
            'margin_left' => 20,
            'margin_right' => 20,
            'margin_top' => 20,
            'margin_bottom' => 20,
            'default_font' => 'sun-exta',
            'tempDir' => storage_path('app/private/mpdf-temp'),
        ]);
        $pdf->WriteHTML($html);

        return $pdf->OutputBinaryData();
    }
}
