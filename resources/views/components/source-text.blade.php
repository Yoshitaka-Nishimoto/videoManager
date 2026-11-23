@props([
    // 表示する本文（貼り付けた本文、分析に使った本文）
    'text' => '',
    // 画像の名前 → 元のページの画像の URL（videos.pasted_images）。名前だけの行を画像にする
    'images' => [],
])

@php
    // リッチテキストで貼った本文の画像（1 行の「![説明](URL)」。PastedHtmlConverter）。
    $imagePattern = '/^!\[([^\]\n]*)\]\((https?:\/\/[^\s)]+)\)$/u';

    // 画像の名前だけの行・画像の行で区切り、文章のかたまりと画像を順に並べる。
    $blocks = [];
    $lines = [];

    foreach (preg_split('/\R/u', (string) $text) as $line) {
        $name = trim($line);
        $image = match (true) {
            $name !== '' && isset($images[$name]) => ['image' => $images[$name], 'name' => $name],
            (bool) preg_match($imagePattern, $name, $match) => ['image' => $match[2], 'name' => $match[1]],
            default => null,
        };

        if ($image !== null) {
            if ($lines !== []) {
                $blocks[] = ['text' => implode("\n", $lines)];
                $lines = [];
            }

            $blocks[] = $image;
        } else {
            $lines[] = $line;
        }
    }

    if ($lines !== []) {
        $blocks[] = ['text' => implode("\n", $lines)];
    }

    // 文章の中の「![説明](URL)」を画像に、「[文字](URL)」と、そのままの URL をリンクにする。それ以外の文字はすべてエスケープする。
    // 箇条書き・表の中の画像（「- ![…](…)」「| ![…](…) |」）は行の途中にあるので、ここで画像にする。
    $linkify = function (string $text): string {
        $html = '';
        $offset = 0;
        $pattern = '/!\[([^\]\n]*)\]\((https?:\/\/[^\s)]+)\)'
            .'|\[([^\]\n]+)\]\(((?:https?:\/\/|mailto:)[^\s)]+)\)'
            .'|https?:\/\/[^\s<>"「」（）、。]+/u';

        preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);

        foreach ($matches as $match) {
            [$whole, $position] = $match[0];
            $html .= e(substr($text, $offset, $position - $offset));
            $offset = $position + strlen($whole);

            if (($match[2][1] ?? -1) >= 0) {
                $html .= '<a href="'.e($match[2][0]).'" target="_blank" rel="noopener noreferrer" class="inline-block align-middle">'
                    .'<img src="'.e($match[2][0]).'" alt="'.e($match[1][0]).'" title="'.e($match[1][0]).'" loading="lazy" referrerpolicy="no-referrer" class="inline-block max-h-48 max-w-full align-middle">'
                    .'</a>';

                continue;
            }

            [$label, $url] = ($match[4][1] ?? -1) >= 0 ? [$match[3][0], $match[4][0]] : [$whole, $whole];
            $html .= '<a href="'.e($url).'" target="_blank" rel="noopener noreferrer" class="text-blue-700 hover:underline dark:text-blue-400">'.e($label).'</a>';
        }

        return $html.e(substr($text, $offset));
    };
@endphp

<div {{ $attributes->merge(['class' => 'max-h-[40rem] overflow-auto text-xs']) }}>
    @foreach ($blocks as $block)
        @if (isset($block['image']))
            <figure wire:key="source-image-{{ $loop->index }}" class="my-2">
                <a href="{{ $block['image'] }}" target="_blank" rel="noopener noreferrer">
                    <img src="{{ $block['image'] }}" alt="{{ $block['name'] }}" loading="lazy" referrerpolicy="no-referrer" class="max-h-96 max-w-full rounded-sm border border-[#19140035] object-contain dark:border-[#3E3E3A]">
                </a>
                @if ($block['name'] !== '')
                    <figcaption class="mt-0.5 text-[#706f6c] dark:text-[#A1A09A]">{{ $block['name'] }}</figcaption>
                @endif
            </figure>
        @else
            <pre wire:key="source-text-{{ $loop->index }}" class="whitespace-pre-wrap break-words">{!! $linkify($block['text']) !!}</pre>
        @endif
    @endforeach
</div>
