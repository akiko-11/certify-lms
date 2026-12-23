@props(['certificate', 'certification' => null, 'icon' => false])

@if ($certificate !== null)
    @php
        if ($certification !== null && $certification->id === $certificate->certification_id) {
            $certificate->setRelation('certification', $certification);
        }
    @endphp
    @can('download', $certificate)
        @if (\Illuminate\Support\Facades\Storage::disk('private')->fileExists($certificate->pdf_path))
            <a href="{{ route('certificates.download', $certificate) }}" {{ $attributes }}>
                @if ($icon)
                    <x-icon name="document-text" class="w-3 h-3" />
                @endif
                {{ $slot }}
            </a>
        @endif
    @endcan
@endif
