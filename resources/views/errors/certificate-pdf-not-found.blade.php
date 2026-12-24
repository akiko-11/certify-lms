@include('errors._layout', [
    'code' => '404',
    'heading' => 'ページが見つかりません',
    'description' => $message,
])
