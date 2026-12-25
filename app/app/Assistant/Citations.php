<?php

namespace App\Assistant;

class Citations
{
    /**
     * Splits "Orders ship within two days [shipping-times]." into pieces of text with their sources.
     *
     * @param  array<string, string>  $titles
     */
    public static function parse(string $text, array $titles = []): array
    {
        $parts = preg_split('/\s*\[([a-z0-9-]+(?:, *[a-z0-9-]+)*)\](?:\([^\s)]*\))?/', trim($text), flags: PREG_SPLIT_DELIM_CAPTURE) ?: [];

        $segments = [];
        foreach (array_chunk([...$parts, ''], 2) as [$said, $names]) {
            $sources = [];
            foreach (array_unique(preg_split('/, */', $names) ?: []) as $name) {
                if (isset($titles[$name])) {
                    $sources[] = ['title' => $titles[$name], 'url' => "/help/{$name}"];
                }
            }
            if ($said !== '' || $sources !== []) {
                $segments[] = ['text' => $said, 'sources' => $sources];
            }
        }

        return $segments;
    }

    public static function toText(array $segments): string
    {
        $text = '';
        foreach ($segments as $segment) {
            $text .= $segment['text'];
            foreach ($segment['sources'] as $source) {
                $text .= ' ['.basename($source['url']).']';
            }
        }

        return $text;
    }
}
