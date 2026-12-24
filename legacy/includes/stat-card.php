<?php
declare(strict_types=1);

/** One summary figure in the site's standard stat card. */
function evs_stat_card(string $icon, string $tone, string $label, $value, string $sub = '', string $unit = ''): string
{
    $e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    return '<div class="stat-card"><div class="stat-icon bg-' . $e($tone) . '"><i class="fas ' . $e($icon) . '" aria-hidden="true"></i></div>'
        . '<div class="stat-info"><span class="stat-label">' . $e($label) . '</span><span class="stat-value">'
        . ($unit !== '' ? '<span class="stat-unit">' . $e($unit) . '</span> ' : '') . $e($value)
        . ($sub !== '' ? '<span class="stat-sub">' . $e($sub) . '</span>' : '') . '</span></div></div>';
}
