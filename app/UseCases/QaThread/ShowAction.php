<?php

declare(strict_types=1);

namespace App\UseCases\QaThread;

use App\Models\QaThread;

/**
 * 質問スレッドの詳細表示に必要な情報を取得する。
 */
final class ShowAction
{
    public function __invoke(QaThread $thread): QaThread
    {
        return $thread
            ->load([
                'user',
                'certification',
                'replies' => fn ($replies) => $replies->orderBy('created_at')->orderBy('id')->with('user'),
            ])
            ->loadCount('replies');
    }
}
