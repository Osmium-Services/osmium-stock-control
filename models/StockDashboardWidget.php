<?php

declare(strict_types=1);

namespace Osmium\Services\StockControl\Models;

/**
 * The dashboard card for products that need reordering, in the shape core's dashboard.widgets hook
 * takes. It only appears once a reorder level has been set somewhere, so a shop not using reorder
 * levels sees no card. Free of the database.
 */
class StockDashboardWidget
{
    private const MAX_LINES = 5;

    /**
     * @param array<int, array{id: int, name: string, quantity: int, reorder_level: int, on_order_qty?: ?int}> $rows Every product that has a reorder level
     * @return array<string, mixed>|null
     */
    public static function build(array $rows, StockCalculator $calculator): ?array
    {
        $noLevelsInUse = $rows === [];
        if ($noLevelsInUse) return null;

        $needing = self::needingReorder($rows, $calculator);

        return [
            'id' => 'stock-reorder',
            'title' => 'Stock to reorder',
            'icon' => 'bx-package',
            'roles' => ['admin', 'editor'],
            'order' => 20,
            'count' => \count($needing),
            'link' => ['label' => 'View all', 'route' => 'stock/?ordering=reorder'],
            'lines' => \array_map(self::line(...), \array_slice($needing, 0, self::MAX_LINES)),
            'emptyText' => 'Nothing needs reordering.',
        ];
    }

    /**
     * @return array<int, array<string, mixed>> Most urgent first: furthest below its level, then by name
     * @param array<int, array<string, mixed>> $rows
     */
    private static function needingReorder(array $rows, StockCalculator $calculator): array
    {
        $needing = \array_filter(
            $rows,
            static fn(array $row): bool => $calculator->stockState((int) $row['quantity'], (int) $row['reorder_level'], isset($row['on_order_qty']) ? (int) $row['on_order_qty'] : null) === 'reorder',
        );

        \usort($needing, static fn(array $a, array $b): int => [(int) $a['quantity'] - (int) $a['reorder_level'], $a['name']] <=> [(int) $b['quantity'] - (int) $b['reorder_level'], $b['name']]);

        return $needing;
    }

    /**
     * @return array{text: string, sub: string, route: string}
     * @param array<string, mixed> $row
     */
    private static function line(array $row): array
    {
        $quantity = (int) $row['quantity'];
        $left = $quantity > 0 ? "{$quantity} left" : 'none left';

        return [
            'text' => (string) $row['name'],
            'sub' => "{$left}, reorder at {$row['reorder_level']}",
            'route' => 'stock/edit/?id=' . (int) $row['id'],
        ];
    }

    /**
     * The "Deliveries overdue" card: products whose expected date has passed. It is an alert, so it
     * only appears when at least one delivery is late.
     *
     * @param array<int, array{id: int, name: string, on_order_qty: ?int, expected_at: ?string}> $rows Every product with units on order
     * @param string $today As Y-m-d
     * @return array<string, mixed>|null
     */
    public static function overdue(array $rows, string $today): ?array
    {
        $late = \array_values(\array_filter(
            $rows,
            static fn(array $row): bool => (int) $row['on_order_qty'] > 0 && ($row['expected_at'] ?? null) !== null && $row['expected_at'] < $today,
        ));

        $nothingLate = $late === [];
        if ($nothingLate) return null;

        \usort($late, static fn(array $a, array $b): int => [$a['expected_at'], $a['name']] <=> [$b['expected_at'], $b['name']]);

        return [
            'id' => 'stock-overdue',
            'title' => 'Deliveries overdue',
            'icon' => 'bx-time-five',
            'roles' => ['admin', 'editor'],
            'order' => 21,
            'count' => \count($late),
            'link' => ['label' => 'View all', 'route' => 'stock/?ordering=overdue'],
            'lines' => \array_map(static fn(array $row): array => self::overdueLine($row, $today), \array_slice($late, 0, self::MAX_LINES)),
            'emptyText' => 'No deliveries are overdue.',
        ];
    }

    /**
     * @return array{text: string, sub: string, route: string}
     * @param array<string, mixed> $row
     */
    private static function overdueLine(array $row, string $today): array
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $row['expected_at']);
        $todayDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $today);
        if ($date === false || $todayDate === false) throw new \UnexpectedValueException('Overdue delivery has an unreadable date');

        $days = (int) $date->diff($todayDate)->days;

        return [
            'text' => (string) $row['name'],
            'sub' => (int) $row['on_order_qty'] . ' due ' . $date->format('j M Y') . ', ' . $days . ($days === 1 ? ' day late' : ' days late'),
            'route' => 'stock/edit/?id=' . (int) $row['id'],
        ];
    }
}
