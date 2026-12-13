<?php

namespace App\Enums;

/**
 * Mirrors contracts/permissions.json "permissions". FT-CONTRACT-01 fails when
 * the two differ; change both together.
 */
enum Permission: string
{
    case PosSell = 'pos.sell';
    case PosDiscount = 'pos.discount';
    case ShiftOwn = 'shift.own';
    case ShiftManage = 'shift.manage';
    case SalesViewAll = 'sales.view_all';
    case SalesReprint = 'sales.reprint';
    case SalesVoid = 'sales.void';
    case SalesReturn = 'sales.return';
    case StockView = 'stock.view';
    case StockReceive = 'stock.receive';
    case StockIssue = 'stock.issue';
    case StockReceiveCancel = 'stock.receive_cancel';
    case StockCount = 'stock.count';
    case StockCountPost = 'stock.count_post';
    case ProductsView = 'products.view';
    case ProductsManage = 'products.manage';
    case ProductsPrice = 'products.price';
    case ProductsImport = 'products.import';
    case CategoriesManage = 'categories.manage';
    case ReportsView = 'reports.view';
    case ReportsCosting = 'reports.costing';
    case SettingsManage = 'settings.manage';
    case UsersManage = 'users.manage';
    case AuditView = 'audit.view';
    case BackupManage = 'backup.manage';
    case ApprovalsGive = 'approvals.give';
}
