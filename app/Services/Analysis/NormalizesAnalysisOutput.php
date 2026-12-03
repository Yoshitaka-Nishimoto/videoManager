<?php

namespace App\Services\Analysis;

use App\Models\KnowledgeNode;
use App\Models\Video;
use Illuminate\Support\Str;

/**
 * 動画・Web ページの分析で共通する、プロンプトに含める既存の概念と、AI の回答の補正。
 */
trait NormalizesAnalysisOutput
{
    /** プロンプトに含める既存の概念の最大数。 */
    private const EXISTING_CONCEPTS_LIMIT = 100;

    /** 1 回の分析から作る出来事の候補の上限。 */
    private const MAX_EVENTS = 5;

    /**
     * 同じ意味の概念に同じ名称を使わせるため、既存の概念の名称を並べる。
     *
     * 情報源から見える概念（共有と、個人の情報源なら持ち主の概念）だけを使い、他の利用者の個人の概念は渡さない。
     * 情報源と同じジャンルの概念を先に、その中では確認済みを先に並べる。
     */
    private function existingConceptsLine(Video $video): string
    {
        $base = fn () => KnowledgeNode::query()
            ->visibleTo($video->owner_id)
            ->where('node_type', KnowledgeNode::TYPE_CONCEPT)
            ->where('status', '!=', KnowledgeNode::STATUS_DEPRECATED)
            ->orderByRaw("case status when 'confirmed' then 0 else 1 end")
            ->latest('id')
            ->limit(self::EXISTING_CONCEPTS_LIMIT);

        $inGenre = $video->genre !== null ? $base()->inGenre($video->genre)->pluck('title') : collect();
        $existing = $inGenre->concat($base()->pluck('title'))->unique()->take(self::EXISTING_CONCEPTS_LIMIT);

        return '既存の概念：'.($existing->isEmpty() ? 'なし' : $existing->implode('、'));
    }

    /**
     * 本文からの引用つきの要点（Web ページ・ファイル）を補正する。本文に見つからない引用は、根拠に戻れないので空にする。
     *
     * @param  array<string, mixed>  $output
     * @return list<array{start_seconds: null, end_seconds: null, point: string, quote: string|null}>
     */
    private function quotedKeyPoints(array $output, string $text): array
    {
        $flatText = $this->flatten($text);

        return collect($output['key_points'] ?? [])
            ->filter(fn ($point) => is_array($point) && filled($point['point'] ?? null))
            ->map(function (array $point) use ($flatText) {
                $quote = trim((string) ($point['quote'] ?? ''));

                return [
                    'start_seconds' => null,
                    'end_seconds' => null,
                    'point' => trim($point['point']),
                    'quote' => $quote !== '' && str_contains($flatText, $this->flatten($quote)) ? $quote : null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * 空白の違いで引用の照合が外れないよう、空白を詰める。
     */
    private function flatten(string $text): string
    {
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * @param  array<string, mixed>  $output
     * @return list<string>
     */
    private function normalizeTopics(array $output): array
    {
        return collect($output['topics'] ?? [])
            ->filter(fn ($topic) => is_string($topic) && filled($topic))
            ->map(fn ($topic) => trim($topic))
            ->values()
            ->all();
    }

    /**
     * 名称の重複を除き、確信度を 0〜1 に収め、存在しない要点の番号を空にする。
     *
     * @param  array<string, mixed>  $output
     * @param  list<array<string, mixed>>  $keyPoints  補正済みの要点
     * @return list<array{title: string, description: string, confidence: float, key_point: int|null}>
     */
    private function normalizeConcepts(array $output, array $keyPoints): array
    {
        return collect($output['concepts'] ?? [])
            ->filter(fn ($concept) => is_array($concept) && filled($concept['title'] ?? null))
            ->unique(fn (array $concept) => trim($concept['title']))
            ->map(fn (array $concept) => [
                'title' => Str::limit(trim($concept['title']), 250, ''),
                'description' => trim($concept['description'] ?? ''),
                'confidence' => round(max(0, min(1, (float) ($concept['confidence'] ?? 0.5))), 3),
                'key_point' => isset($keyPoints[$concept['key_point'] ?? -1]) ? (int) $concept['key_point'] : null,
            ])
            ->values()
            ->all();
    }

    /**
     * 語られた出来事を整える。日付は「2025」「2025-10」「2025-10-04」の形だけ受け付け、形から精度を決める（読めなければ日付なし）。
     * 種類が分からなければ「節目」、関わる概念はこの分析で抽出した概念の名称だけ残す。
     *
     * @param  array<string, mixed>  $output
     * @param  list<array<string, mixed>>  $keyPoints  補正済みの要点
     * @param  list<array{title: string}>  $concepts  補正済みの概念
     * @return list<array{title: string, description: string, kind: string, occurred_at: ?string, precision: ?string, key_point: int|null, concepts: list<string>}>
     */
    private function normalizeEvents(array $output, array $keyPoints, array $concepts): array
    {
        $conceptTitles = array_column($concepts, 'title');

        return collect($output['events'] ?? [])
            ->filter(fn ($event) => is_array($event) && filled($event['title'] ?? null))
            ->unique(fn (array $event) => trim($event['title']).'|'.trim((string) ($event['date'] ?? '')))
            ->take(self::MAX_EVENTS)
            ->map(function (array $event) use ($keyPoints, $conceptTitles) {
                [$occurredAt, $precision] = $this->eventDate((string) ($event['date'] ?? ''));

                return [
                    'title' => Str::limit(trim($event['title']), 250, ''),
                    'description' => trim((string) ($event['description'] ?? '')),
                    'kind' => array_key_exists($event['kind'] ?? '', KnowledgeNode::eventKindLabels()) ? $event['kind'] : KnowledgeNode::EVENT_MILESTONE,
                    'occurred_at' => $occurredAt,
                    'precision' => $precision,
                    'key_point' => isset($keyPoints[$event['key_point'] ?? -1]) ? (int) $event['key_point'] : null,
                    'concepts' => collect($event['concepts'] ?? [])
                        ->filter(fn ($title) => is_string($title) && in_array(trim($title), $conceptTitles, true))
                        ->map(fn (string $title) => trim($title))
                        ->unique()
                        ->values()
                        ->all(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * 「2025」「2025-10」「2025-10-04」を、日付（Y-m-d。精度に合わせて切り下げ）と精度にする。読めなければ [null, null]。
     *
     * @return array{0: ?string, 1: ?string}
     */
    private function eventDate(string $date): array
    {
        $date = trim($date);

        if (! preg_match('/^(\d{4})(?:-(\d{2})(?:-(\d{2}))?)?$/', $date, $parts)) {
            return [null, null];
        }

        $year = (int) $parts[1];
        $month = isset($parts[2]) ? (int) $parts[2] : 1;
        $day = isset($parts[3]) ? (int) $parts[3] : 1;

        if ($year < 1000 || ! checkdate($month, $day, $year)) {
            return [null, null];
        }

        $precision = match (true) {
            isset($parts[3]) => KnowledgeNode::PRECISION_DAY,
            isset($parts[2]) => KnowledgeNode::PRECISION_MONTH,
            default => KnowledgeNode::PRECISION_YEAR,
        };

        return [sprintf('%04d-%02d-%02d', $year, $month, $day), $precision];
    }
}
