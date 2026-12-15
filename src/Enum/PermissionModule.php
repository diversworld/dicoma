<?php

declare(strict_types=1);

namespace App\Enum;

enum PermissionModule: string
{
    case MEMBERSHIP = 'membership';
    case MEMBERSHIP_APPROVAL = 'membership_approval';
    case FINANCE = 'finance';
    case TRAINING = 'training';
    case SPORT = 'sport';
    case EQUIPMENT = 'equipment';
    case EQUIPMENT_CASH = 'equipment_cash';
    case BAR_DUTY = 'bar_duty';
    case BAR_CASH = 'bar_cash';
    case WEBSITE = 'website';
    case FILES = 'files';
    case FILES_ROOT = 'files_root';
    case SYSTEM = 'system';
    case GOVERNANCE = 'governance';
    case ACCOUNTING = 'accounting';
    case AUDIT = 'audit';

    public function label(): string
    {
        return match ($this) {
            self::MEMBERSHIP => 'Mitglieder und Mitgliedschaft',
            self::MEMBERSHIP_APPROVAL => 'Aufnahmeanträge entscheiden',
            self::FINANCE => 'Finanzen und Beiträge',
            self::TRAINING => 'Ausbildung und Kurse',
            self::SPORT => 'Sport und Wettkampf',
            self::EQUIPMENT => 'Ausrüstung und TÜV',
            self::EQUIPMENT_CASH => 'Gerätekasse',
            self::BAR_DUTY => 'Thekendienst',
            self::BAR_CASH => 'Thekenkasse',
            self::WEBSITE => 'Website und Veranstaltungen',
            self::FILES => 'Dateiverwaltung',
            self::FILES_ROOT => 'Dateiverwaltung: Hauptordner',
            self::SYSTEM => 'System- und Rollenverwaltung',
            self::GOVERNANCE => 'Vorstand, Sitzungen und Beschlüsse',
            self::ACCOUNTING => 'Buchhaltung und Jahresabschluss',
            self::AUDIT => 'Audit, Datenschutz und Aufbewahrung',
        };
    }

    public function isDelegable(): bool
    {
        return match ($this) {
            self::MEMBERSHIP, self::TRAINING, self::SPORT, self::EQUIPMENT, self::WEBSITE, self::FILES => true,
            self::MEMBERSHIP_APPROVAL, self::FINANCE, self::GOVERNANCE, self::ACCOUNTING, self::AUDIT, self::EQUIPMENT_CASH, self::BAR_DUTY, self::BAR_CASH, self::SYSTEM, self::FILES_ROOT => false,
        };
    }

    public function supports(PermissionAction $action): bool
    {
        return $this !== self::MEMBERSHIP_APPROVAL || $action === PermissionAction::EDIT;
    }
}
