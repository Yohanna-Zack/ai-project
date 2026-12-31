<?php

function calculateProfitForPeriod(PDO $pdo, string $startDateTime, string $endDateTime): array
{
    if ($startDateTime >= $endDateTime) {
        throw new InvalidArgumentException('The profit period end must be after its start.');
    }

    $params = [
        ':start_date' => $startDateTime,
        ':end_date' => $endDateTime,
    ];

    $salesStmt = $pdo->prepare('SELECT COALESCE(SUM(si.subtotal - si.discount_amount), 0) AS net_sales, COALESCE(SUM(si.unit_cost * si.quantity), 0) AS cost_of_goods_sold, COALESCE(SUM(CASE WHEN si.unit_cost = 0 THEN si.quantity ELSE 0 END), 0) AS unknown_cost_quantity FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE s.sale_date >= :start_date AND s.sale_date < :end_date');
    $salesStmt->execute($params);
    $sales = $salesStmt->fetch();

    $refundStmt = $pdo->prepare('SELECT COALESCE(SUM(ri.refund_amount - ROUND(si.tax_amount * ri.quantity / si.quantity, 2)), 0) FROM sale_return_items ri JOIN sale_returns r ON r.id = ri.sale_return_id JOIN sale_items si ON si.id = ri.sale_item_id WHERE r.created_at >= :start_date AND r.created_at < :end_date');
    $refundStmt->execute($params);
    $refunds = (float) $refundStmt->fetchColumn();

    $restockStmt = $pdo->prepare('SELECT COALESCE(SUM(ri.quantity * si.unit_cost), 0) FROM sale_return_items ri JOIN sale_returns r ON r.id = ri.sale_return_id JOIN sale_items si ON si.id = ri.sale_item_id WHERE ri.restocked = 1 AND r.created_at >= :start_date AND r.created_at < :end_date');
    $restockStmt->execute($params);
    $restockedCost = (float) $restockStmt->fetchColumn();

    $expenseStmt = $pdo->prepare('SELECT COALESCE(SUM(amount), 0) FROM operating_expenses WHERE created_at >= :start_date AND created_at < :end_date');
    $expenseStmt->execute($params);
    $expenses = (float) $expenseStmt->fetchColumn();

    $unknownCostQuantity = (int) $sales['unknown_cost_quantity'];

    return [
        'net_sales' => (float) $sales['net_sales'],
        'refunds' => $refunds,
        'cost_of_goods_sold' => (float) $sales['cost_of_goods_sold'],
        'restocked_cost' => $restockedCost,
        'expenses' => $expenses,
        'unknown_cost_quantity' => $unknownCostQuantity,
        'profit' => $unknownCostQuantity > 0
            ? null
            : (float) $sales['net_sales'] - $refunds - (float) $sales['cost_of_goods_sold'] + $restockedCost - $expenses,
    ];
}
