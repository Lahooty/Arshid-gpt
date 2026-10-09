<?php

declare(strict_types=1);

namespace Modules\Identity\Domain\Authorization;

/**
 * Stable primary-position codes used to select a user's initial workspace.
 * These codes never grant permissions by themselves.
 */
enum PositionCode: string
{
    case OWNER = '1000';
    case SUPER_ADMIN = '1010';
    case SALES = '1020';
    case FINANCE = '1030';
    case INVENTORY = '1040';
    case LOGISTICS = '1050';
    case WRITER = '1060';
    case SENIOR_WRITER_CONTENT_MANAGER = '1070';
    case SEO = '1080';
    case SENIOR_MANAGER = '1090';
    case EXECUTIVE_MANAGER = '1100';
    case PRODUCT_CATALOG_MANAGER = '1110';
    case DATA_ENTRY = '1120';
    case CUSTOMER_SUPPORT = '1130';
    case ORDER_MANAGER = '1140';
    case PROCUREMENT = '1150';
    case MARKETING = '1160';
    case SITE_PAGE_DESIGNER = '1180';
    case DEVELOPER = '1190';
    case SITE_MANAGER = '1200';
    case HUMAN_RESOURCES = '1210';
    case QUALITY_CONTROL = '1220';
    case ANALYST_REPORTING = '1230';
    case AUDITOR = '1240';
    case INTEGRATION_MANAGER = '1250';
    case STUDENT = '1260';
    case TEACHER = '1270';
    case SUBSCRIBER = '1280';
    case GUEST = '1290';
    case CLASS_MANAGER = '1300';

    public function workspaceKey(): string
    {
        return strtolower(str_replace('_', '-', $this->name));
    }

    public function label(): string
    {
        return match ($this) {
            self::OWNER => 'Owner',
            self::SUPER_ADMIN => 'Super Admin',
            self::SALES => 'Sales',
            self::FINANCE => 'Finance',
            self::INVENTORY => 'Inventory',
            self::LOGISTICS => 'Logistics',
            self::WRITER => 'Writer',
            self::SENIOR_WRITER_CONTENT_MANAGER => 'Senior Writer / Content Manager',
            self::SEO => 'SEO',
            self::SENIOR_MANAGER => 'Senior Manager',
            self::EXECUTIVE_MANAGER => 'Executive Manager',
            self::PRODUCT_CATALOG_MANAGER => 'Product and Catalog Manager',
            self::DATA_ENTRY => 'Data Entry',
            self::CUSTOMER_SUPPORT => 'Customer Support',
            self::ORDER_MANAGER => 'Order Manager',
            self::PROCUREMENT => 'Procurement',
            self::MARKETING => 'Marketing',
            self::SITE_PAGE_DESIGNER => 'Site and Page Designer',
            self::DEVELOPER => 'Developer',
            self::SITE_MANAGER => 'Site Manager',
            self::HUMAN_RESOURCES => 'Human Resources',
            self::QUALITY_CONTROL => 'Quality Control',
            self::ANALYST_REPORTING => 'Analyst and Reporting',
            self::AUDITOR => 'Auditor',
            self::INTEGRATION_MANAGER => 'Integration Manager',
            self::STUDENT => 'Student',
            self::TEACHER => 'Teacher',
            self::SUBSCRIBER => 'Subscriber',
            self::GUEST => 'Guest Member',
            self::CLASS_MANAGER => 'Class Scheduling and Management',
        };
    }
}
