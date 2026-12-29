<?php

declare(strict_types=1);

/** Test page: a slideshow at the top (its first image is the largest one), a grid of images and a full-height section. $base = URL prefix of the images. */
return static function (string $base): string {
    $el = static fn(string $type, array $props = [], array $children = []): object => (object) (['type' => $type, 'props' => (object) $props] + ($children ? ['children' => $children] : []));
    $section = static fn(array $props, object ...$content): object => $el('section', $props + ['style' => 'default', 'width' => 'default'], [$el('row', [], [$el('column', [], $content)])]);
    $items = static fn(string $type): array => array_map(static fn(int $n): object => $el($type, ['image' => "{$base}/s{$n}.png", 'image_alt' => "Image {$n}", 'title' => "Title {$n}"]), [1, 2, 3]);
    $sections = [
        $section(['id' => 't-show'], $el('slideshow', ['id' => 'show', 'slideshow_ratio' => '16:9', 'slidenav' => 'default'], $items('slideshow_item'))),
        $section(['id' => 't-grid'], $el('grid', ['id' => 'grid', 'grid_default' => '1', 'grid_medium' => '3', 'show_title' => true, 'show_image' => true], $items('grid_item'))),
        $section(['id' => 't-end', 'height' => 'full'], $el('headline', ['id' => 'end', 'content' => 'The end'])),
    ];

    return '<!-- ' . json_encode(['type' => 'layout', 'children' => $sections, 'version' => '5.0.60'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . ' -->';
};
