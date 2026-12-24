@extends('layouts.app')

@php
    use App\Enums\PaymentStatus;

    $pending = $payment->status === PaymentStatus::Pending;
    $completed = $payment->status === PaymentStatus::Completed;
    $heading = match ($payment->status) {
        PaymentStatus::Pending => '決済確認中',
        PaymentStatus::Completed => 'お支払いが完了しました',
        PaymentStatus::Failed => 'お支払いは完了しませんでした',
        PaymentStatus::Refunded => '返金済み',
    };
@endphp

@section('title', $heading)

@section('content')
    <div class="max-w-xl mx-auto mt-8">
        <x-card padding="lg" shadow="md" class="text-center">
            @if ($completed)
                <div class="mx-auto w-16 h-16 rounded-full bg-success-50 text-success-600 flex items-center justify-center">
                    <x-icon name="check-circle" variant="solid" class="w-10 h-10" />
                </div>
            @endif
            <h1 class="text-xl font-bold text-ink-900 mt-4">{{ $heading }}</h1>
            <p class="text-sm text-ink-600 mt-2">
                @if ($completed)
                    購入分は残面談回数に反映されました。
                @elseif ($pending)
                    決済状況の反映には時間がかかる場合があります。再購入せず、このページで購入状態を確認してください。確認中の状態が続く場合は運営にお問い合わせください。
                @elseif ($payment->status === PaymentStatus::Failed)
                    この購入による残面談回数の追加はありません。
                @else
                    返金の詳細は運営にお問い合わせください。
                @endif
            </p>

            <dl class="mt-6 grid grid-cols-2 gap-3 text-left text-sm bg-ink-50 rounded-md p-4">
                <dt class="text-ink-500">プラン</dt>
                <dd class="text-ink-900">{{ $payment->pack_name }}</dd>
                <dt class="text-ink-500">面談回数</dt>
                <dd class="text-ink-900 tabular-nums">{{ $payment->quantity }} 回</dd>
                <dt class="text-ink-500">金額</dt>
                <dd class="text-ink-900 tabular-nums">¥{{ number_format($payment->amount) }}</dd>
                <dt class="text-ink-500">決済ステータス</dt>
                <dd class="text-ink-900">{{ $payment->status->label() }}</dd>
            </dl>
            @if ($pending)
                <div class="mt-4 flex flex-wrap items-center justify-center gap-2">
                    <x-link-button href="{{ route('meeting-quota.success', ['purchase' => $payment->id]) }}" variant="ghost">購入状態を更新</x-link-button>
                    @if ($resumeToken)
                        <form method="POST" action="{{ route('meeting-quota.checkout.create') }}">
                            @csrf
                            <input type="hidden" name="purchase_token" value="{{ $resumeToken }}">
                            <x-button type="submit" variant="ghost">元の購入操作を再開</x-button>
                        </form>
                    @endif
                </div>
            @endif

            <div class="mt-6 flex items-center justify-center gap-2">
                <x-link-button href="{{ route('dashboard.index') }}" variant="primary">
                    <x-icon name="home" class="w-4 h-4" />
                    ダッシュボードへ戻る
                </x-link-button>
                <x-link-button href="{{ route('meeting-quota.history') }}" variant="ghost">
                    面談回数履歴を見る
                </x-link-button>
            </div>
        </x-card>
    </div>
@endsection
