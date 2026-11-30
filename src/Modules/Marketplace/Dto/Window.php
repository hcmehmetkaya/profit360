<?php
declare(strict_types=1);

namespace Profit360\Modules\Marketplace\Dto;

/** Tarih penceresi (gün bazlı, her iki uç dahil). */
final class Window
{
    public function __construct(public readonly string $from, public readonly string $to) // Y-m-d
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) throw new \InvalidArgumentException('Pencere tarihi Y-m-d olmalı.');
    }

    /** @return string[] gün listesi */
    public function days(): array
    {
        $out = []; for ($d = $this->from; $d <= $this->to; $d = date('Y-m-d', strtotime($d . ' +1 day'))) $out[] = $d;
        return $out;
    }
}
