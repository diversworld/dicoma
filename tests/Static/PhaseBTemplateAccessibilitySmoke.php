<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$failures = [];
$templates = [
    'templates/admin/accounting/index.html.twig',
    'templates/admin/privacy/index.html.twig',
    'templates/admin/communication/index.html.twig',
    'templates/membership/member.html.twig',
];
foreach ($templates as $template) {
    $source = file_get_contents($root.'/'.$template);
    if ($source === false) { $failures[] = $template.' missing'; continue; }
    preg_match_all('/<(input|select|textarea)\b/i', $source, $controls);
    preg_match_all('/<label\b/i', $source, $labels);
    $hidden = substr_count(strtolower($source), 'type="hidden"');
    if (count($labels[0]) < max(0, count($controls[0]) - $hidden)) {
        $failures[] = $template.' has fewer labels than visible controls';
    }
}
$css = file_get_contents($root.'/public/css/accessibility.css');
$tokens = file_get_contents($root.'/public/css/theme-variables.css');
if ($css === false || $tokens === false
    || !str_contains($css, 'outline: 3px solid var(--dw-amber-800)')
    || !preg_match('/--dw-amber-800:\s*#([0-9a-f]{6})\s*;/i', $tokens, $match)) {
    $failures[] = 'visible high-contrast focus style missing';
} else {
    $rgb = array_map(static function (string $hex): float {
        $value = hexdec($hex) / 255;
        return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
    }, str_split($match[1], 2));
    $luminance = 0.2126 * $rgb[0] + 0.7152 * $rgb[1] + 0.0722 * $rgb[2];
    if (1.05 / ($luminance + 0.05) < 3) {
        $failures[] = 'focus style has insufficient contrast against white';
    }
}
if ($failures !== []) {
    fwrite(STDERR, implode(PHP_EOL, $failures).PHP_EOL);
    exit(1);
}
