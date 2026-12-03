<?php

namespace App\Console\Commands;

use App\Services\Knowledge\CodeChangeEvents;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('knowledge:events-from-code-changes')]
#[Description('適用したコードの変更のうち、出来事がまだないものから「変更」の出来事の候補を作る（public_docs/context_tables.md）')]
class ProposeCodeChangeEvents extends Command
{
    public function handle(CodeChangeEvents $events): int
    {
        $created = $events->proposeMissing();

        $this->info("出来事の候補を {$created} 件作りました。知識一覧の「候補」から採用してください。");

        return self::SUCCESS;
    }
}
