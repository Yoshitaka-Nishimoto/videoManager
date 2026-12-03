<?php

namespace App\Console\Commands;

use App\Services\Knowledge\KnowledgeGraphView;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

#[Signature('knowledge:graph-colors')]
#[Description('知識入りの graph.html の出来事のノードを、出来事の色・大きさにする（bin/knowledge-graph の最後に実行する）')]
class ColorKnowledgeGraphEvents extends Command
{
    public function handle(KnowledgeGraphView $view): int
    {
        $path = (string) config('services.knowledge_graph.html');

        if (! is_file($path)) {
            $this->error('graph.html がありません。bin/knowledge-graph で作ってください。');

            return self::FAILURE;
        }

        $html = $view->colorEvents((string) file_get_contents($path));

        if ($html === null) {
            $this->error('graph.html の形が想定と違うため、色を付けられませんでした（RAW_NODES の行がない）。');

            return self::FAILURE;
        }

        File::put($path, $html);
        $this->info('graph.html の出来事のノードに色を付けました。');

        return self::SUCCESS;
    }
}
