<?php

namespace App\Http\Controllers;

use App\Models\KnowledgeNode;
use App\Services\Knowledge\KnowledgeChat;
use App\Services\Knowledge\KnowledgeGraphView;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * 知識入りの graph.html（bin/knowledge-graph で作る。共有の知識だけ）を返す。
 * - ?node={知識ノードの id}：そのノードから関係でたどれる部分だけ（?depth=1〜5、既定 2）。
 * - ?node=…&mode=ai：知識への質問で、そのノードを入口にしたとき AI に渡す範囲と同じ部分だけ（?status= で状態。既定は確認済み）。
 */
class KnowledgeGraphController extends Controller
{
    public const MODE_AI = 'ai';

    public function __invoke(Request $request, KnowledgeGraphView $view): Response
    {
        $path = (string) config('services.knowledge_graph.html');
        abort_unless(is_file($path), 404, 'graph.html がまだありません。bin/knowledge-graph で作ってください。');

        $request->validate([
            'node' => ['nullable', 'integer', 'min:1', 'required_with:mode'],
            'depth' => ['nullable', 'integer', 'min:1', 'max:'.KnowledgeGraphView::MAX_DEPTH],
            'mode' => ['nullable', Rule::in([self::MODE_AI])],
            'status' => ['nullable', Rule::in(KnowledgeChat::STATUSES)],
        ]);

        if (! $request->filled('node')) {
            return response()->file($path);
        }

        $html = file_get_contents($path);
        $node = $request->integer('node');

        $html = $request->input('mode') === self::MODE_AI
            ? $view->asAi($html, $request->user(), $node, $request->input('status', KnowledgeNode::STATUS_CONFIRMED))
            : $view->around($html, $node, $request->integer('depth', KnowledgeGraphView::DEPTH));

        abort_if($html === null, 404, 'このノードは graph.html にありません（個人の知識か、作った後に増えたノード）。bin/knowledge-graph で作り直してください。');

        return response($html)->header('Content-Type', 'text/html; charset=UTF-8');
    }
}
