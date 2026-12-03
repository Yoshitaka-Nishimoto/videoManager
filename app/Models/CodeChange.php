<?php

namespace App\Models;

use App\Services\Knowledge\CodeChangeEvents;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Throwable;

#[Fillable(['path', 'language', 'status', 'reason', 'diff', 'ast_errors', 'symbols_added', 'symbols_removed', 'tool_call_id'])]
class CodeChange extends Model
{
    public const STATUS_APPLIED = 'applied';

    public const STATUS_REJECTED = 'rejected';

    /**
     * 適用した変更は、知識の「変更」の出来事の候補にする（public_docs/context_tables.md）。
     * 候補を作れなくても（関係の種類がないなど）、コードの変更そのものは止めない。
     */
    protected static function booted(): void
    {
        static::created(function (CodeChange $change) {
            if (! $change->isApplied()) {
                return;
            }

            try {
                app(CodeChangeEvents::class)->propose($change);
            } catch (Throwable $e) {
                Log::warning('コードの変更から出来事の候補を作れませんでした。', ['code_change_id' => $change->id, 'error' => $e->getMessage()]);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'ast_errors' => 'array',
            'symbols_added' => 'array',
            'symbols_removed' => 'array',
        ];
    }

    public function isApplied(): bool
    {
        return $this->status === self::STATUS_APPLIED;
    }
}
