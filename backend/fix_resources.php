<?php

declare(strict_types=1);

$files = glob('app/Filament/Resources/*.php');
foreach ($files as $f) {
    if (strpos($f, '.bak') !== false || strpos($f, '.fixed') !== false) {
        continue;
    }
    $content = file_get_contents($f);
    $originalContent = $content;

    // Fix 1: Add Model import if needed (after declare and before namespace)
    if (strpos($content, 'canEdit(Model $record)') !== false && strpos($content, 'use Illuminate\\Database\\Eloquent\\Model;') === false) {
        // Find the position after declare(strict_types=1);
        if (preg_match('/^(declare\(strict_types=1\);)/m', $content, $matches, PREG_OFFSET_CAPTURE)) {
            $insertPos = $matches[0][1] + strlen($matches[0][0]);
            $content = substr($content, 0, $insertPos)."\nuse Illuminate\\Database\\Eloquent\\Model;".substr($content, $insertPos);
        }
    }

    // Fix 2: Add Resource import if needed
    if (strpos($content, 'extends Resource') !== false && strpos($content, 'use Filament\\Resources\\Resource;') === false) {
        if (preg_match('/^(declare\(strict_types=1\);)/m', $content, $matches, PREG_OFFSET_CAPTURE)) {
            $insertPos = $matches[0][1] + strlen($matches[0][0]);
            // Check if Model import was already added
            if (strpos($content, 'use Illuminate\\Database\\Eloquent\\Model;') !== false) {
                // Find the last use statement
                if (preg_match('/^(use [^;]+;)/m', $content, $matches, PREG_OFFSET_CAPTURE)) {
                    $lastUsePos = 0;
                    while (preg_match('/^(use [^;]+;)/m', substr($content, $lastUsePos), $matches, PREG_OFFSET_CAPTURE)) {
                        $lastUsePos += $matches[0][1] + strlen($matches[0][0]);
                    }
                    $content = substr($content, 0, $lastUsePos)."\nuse Filament\\Resources\\Resource;".substr($content, $lastUsePos);
                }
            } else {
                $content = substr($content, 0, $insertPos)."\nuse Filament\\Resources\\Resource;".substr($content, $insertPos);
            }
        }
    }

    // Fix 3: Fix ?-> ?? chaining
    // Pattern: $var->prop?->prop ?? 'value'  or  $var?->prop ?? 'value'
    $content = preg_replace_callback(
        '/(\\\$[a-zA-Z0-9_]+(?:->[a-zA-Z0-9_]+)*\\?->[a-zA-Z0-9_]+) \?\? /',
        function ($matches) {
            return '(('.$matches[1].') ?? ';
        },
        $content
    );

    // Fix 4: Fix ?-> ?? chaining for simpler case
    $content = preg_replace_callback(
        '/(\\\$[a-zA-Z0-9_]+\\?->[a-zA-Z0-9_]+) \?\? /',
        function ($matches) {
            return '(('.$matches[1].') ?? ';
        },
        $content
    );

    if ($content !== $originalContent) {
        file_put_contents($f, $content);
        echo "Fixed: $f\n";
    }
}

echo "Done\n";
