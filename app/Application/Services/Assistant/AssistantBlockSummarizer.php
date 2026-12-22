<?php

declare(strict_types=1);

namespace App\Application\Services\Assistant;

/**
 * Converts structured assistant response blocks into a compact plain-text summary (<= 4000 chars)
 * suitable for LLM conversation history replay without sending raw rows or rendering metadata.
 */
final class AssistantBlockSummarizer
{
    public const MAX_LENGTH = 4000;
    public const FALLBACK = 'Respuesta generada.';

    /**
     * @param list<array<string, mixed>> $blocks
     */
    public function summarize(array $blocks): string
    {
        $parts = [];

        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }

            $summary = $this->summarizeBlock($block);
            if ($summary !== '') {
                $parts[] = $summary;
            }
        }

        $joined = trim(implode("\n\n", $parts));
        if ($joined === '') {
            return self::FALLBACK;
        }

        if (mb_strlen($joined, 'UTF-8') <= self::MAX_LENGTH) {
            return $joined;
        }

        return rtrim(mb_substr($joined, 0, self::MAX_LENGTH - 1, 'UTF-8')) . '…';
    }

    /**
     * @param array<string, mixed> $block
     */
    private function summarizeBlock(array $block): string
    {
        $type = isset($block['type']) && is_string($block['type']) ? $block['type'] : '';

        return match ($type) {
            'text' => $this->summarizeText($block),
            'kpis' => $this->summarizeKpis($block),
            'table' => $this->summarizeTable($block),
            'chart' => $this->summarizeChart($block),
            'timeline' => $this->summarizeTimeline($block),
            'paddock_map' => $this->summarizePaddockMap($block),
            'action' => $this->summarizeAction($block),
            'confirmation' => $this->stringField($block, 'summary'),
            'choice' => $this->summarizeChoice($block),
            default => '',
        };
    }

    /**
     * The question and its options, so the next turn knows what the picked option answers.
     *
     * @param array<string, mixed> $block
     */
    private function summarizeChoice(array $block): string
    {
        $labels = [];
        foreach (is_array($block['options'] ?? null) ? $block['options'] : [] as $option) {
            if (is_array($option) && is_string($option['label'] ?? null) && $option['label'] !== '') {
                $labels[] = $option['label'];
            }
        }
        $question = $this->stringField($block, 'question');

        return $labels === [] ? $question : trim("{$question} Opciones: " . implode(' / ', $labels) . '.');
    }

    /** @param array<string, mixed> $block */
    private function summarizeText(array $block): string
    {
        return $this->stringField($block, 'markdown');
    }

    /** @param array<string, mixed> $block */
    private function summarizeKpis(array $block): string
    {
        $title = $this->stringField($block, 'title');
        $items = is_array($block['items'] ?? null) ? $block['items'] : [];
        $rendered = [];

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $label = $this->stringField($item, 'label');
            if ($label === '') {
                continue;
            }
            $value = $item['value'] ?? null;
            $valueStr = $value === null ? 's/d' : (is_scalar($value) ? (string) $value : '');
            $unit = $this->stringField($item, 'unit');
            $entry = trim("{$label}: {$valueStr}" . ($unit !== '' ? " {$unit}" : ''));
            $rendered[] = $entry;
        }

        if ($rendered === []) {
            return $title;
        }

        $body = implode(' · ', $rendered);

        return $title !== '' ? "{$title}: {$body}" : $body;
    }

    /** @param array<string, mixed> $block */
    private function summarizeTable(array $block): string
    {
        $title = $this->stringField($block, 'title');
        $rows = is_array($block['rows'] ?? null) ? $block['rows'] : [];
        $totalRows = isset($block['total_rows']) && is_numeric($block['total_rows'])
            ? (int) $block['total_rows']
            : count($rows);

        $columns = [];
        foreach (is_array($block['columns'] ?? null) ? $block['columns'] : [] as $col) {
            if (is_array($col)) {
                $label = $this->stringField($col, 'label');
                if ($label !== '') {
                    $columns[] = $label;
                }
            }
        }

        $header = $title !== '' ? "Tabla {$title}" : 'Tabla';
        $header .= " ({$totalRows} " . ($totalRows === 1 ? 'fila' : 'filas') . ')';

        if ($columns !== []) {
            $header .= ': ' . implode(', ', array_slice($columns, 0, 8));
        }

        return $header;
    }

    /** @param array<string, mixed> $block */
    private function summarizeChart(array $block): string
    {
        $title = $this->stringField($block, 'title');
        $kind = $this->stringField($block, 'kind');
        $rows = is_array($block['rows'] ?? null) ? $block['rows'] : [];
        $count = count($rows);

        $label = $kind !== '' ? "Gráfico ({$kind})" : 'Gráfico';
        if ($title !== '') {
            $label .= ": {$title}";
        }

        return "{$label} ({$count} " . ($count === 1 ? 'punto' : 'puntos') . ')';
    }

    /** @param array<string, mixed> $block */
    private function summarizeTimeline(array $block): string
    {
        $title = $this->stringField($block, 'title');
        $events = is_array($block['events'] ?? null) ? $block['events'] : [];
        $count = count($events);

        $header = $title !== '' ? "Línea de tiempo: {$title}" : 'Línea de tiempo';
        $header .= " ({$count} " . ($count === 1 ? 'evento' : 'eventos') . ')';

        $snippets = [];
        foreach (array_slice($events, 0, 5) as $event) {
            if (!is_array($event)) {
                continue;
            }
            $date = $this->stringField($event, 'date');
            $label = $this->stringField($event, 'label');
            $entry = trim("{$date} {$label}");
            if ($entry !== '') {
                $snippets[] = $entry;
            }
        }

        return $snippets !== [] ? $header . ' — ' . implode('; ', $snippets) : $header;
    }

    /** @param array<string, mixed> $block */
    private function summarizePaddockMap(array $block): string
    {
        $paddocks = array_filter(is_array($block['paddocks'] ?? null) ? $block['paddocks'] : [], 'is_array');
        $highlighted = is_array($block['highlighted_ids'] ?? null) ? $block['highlighted_ids'] : null;
        $shown = $highlighted === null
            ? $paddocks
            : array_filter($paddocks, static fn (array $p): bool => in_array($p['id'] ?? null, $highlighted, true));
        $names = array_filter(array_map(fn (array $p): string => $this->stringField($p, 'name'), $shown));
        $header = trim('Mapa de potreros: ' . $this->stringField($block, 'title'), ': ');

        return $names === [] ? $header : $header . ' — ' . implode(', ', array_slice($names, 0, 15));
    }

    /** @param array<string, mixed> $block */
    private function summarizeAction(array $block): string
    {
        $label = $this->stringField($block, 'label');
        $route = $this->stringField($block, 'route');

        if ($label === '' && $route === '') {
            return '';
        }

        return $route !== '' ? "Acción: {$label} ({$route})" : "Acción: {$label}";
    }

    /** @param array<string, mixed> $data */
    private function stringField(array $data, string $key): string
    {
        return isset($data[$key]) && is_string($data[$key]) ? trim($data[$key]) : '';
    }
}
