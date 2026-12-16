<?php

namespace App\Support;

/**
 * Role "admin" dipakai di Tab kantor (satu perangkat, banyak orang, seperti admin kasir): boleh menginput data harian, tetapi tidak
 * menyentuh hal penting atau sensitif (keputusan pemilik 2026-12-14). Daftar di sini adalah nama dasar menu (kunci "Akses Menu" di
 * UserResource) yang ditutup untuk role ini, apa pun isi menu_access-nya. Akses penuh (super_admin/direksi) tidak terpengaruh.
 */
final class DeskAdminPolicy
{
    public const ROLE = 'admin';

    /** Menu yang tidak muncul dan tidak bisa dibuka sama sekali. */
    public const HIDDEN = [
        // Omzet dan penjualan
        'InvoiceSalesReport', 'SalesSummaryReport', 'SalesByPeriodReport', 'SalesByOutletReport', 'PaymentBookReport', 'RefundReport',
        'VoidReport', 'LayananReport', 'ProductSalesReport', 'SalesDashboard', 'SalesResource', 'NonSalesMaterialUsageReport',
        // Karyawan: yang terbuka hanya Absen Saya, Absensi Karyawan, dan Koreksi Absensi
        'TechnicianResource', 'AttendanceReport', 'WorkScheduleCalendarReport', 'EmployeeTypeResource', 'LeaveRequestResource',
        'OvertimeRequestResource', 'FieldDutyRequestResource', 'PartialLeaveRequestResource', 'LeaveTypeResource', 'CompanyPolicyResource',
        'EmployeeChecklistItemResource', 'ChecklistTemplateResource', 'WarningLetterResource', 'ContractExtensionResource', 'ShiftResource',
        'WorkScheduleResource', 'PayrollResource', 'AttendanceDeductionRuleResource', 'PayrollItemCategoryResource', 'SalaryGradeResource',
        'EmployeeDataCompletenessReport', 'InstallerCompetencyReport', 'PpeTypeResource', 'PpeIssuanceResource', 'EmployeeTrainingResource',
        'SafetyIncidentResource', 'PerformanceReviewResource', 'HrDashboard',
        // Keuangan
        'FinanceCategoryResource', 'FinanceTransactionResource', 'FinanceReport', 'TrialBalanceReport', 'LedgerReconciliationReport',
        'PaymentAccountResource', 'CashTransferResource', 'CashBalanceReport', 'CashCountResource', 'BudgetResource', 'BudgetVsActualReport',
        'IncomeStatementReport', 'GeneralLedgerReport', 'BalanceSheetReport', 'CashFlowReport', 'PayableResource', 'SupplierResource',
        'RecurringBillTemplateResource', 'ReceivableResource', 'FinanceDashboard', 'MonthlyIncomeStatementReport', 'PayableAgingReport',
        'ReceivableAgingReport', 'ChartOfAccountResource', 'JournalEntryResource', 'BankStatementLineResource',
        // Sistem, persetujuan, dan pengaturan
        'TransactionApprovalRequestResource', 'FinanceTransactionApprovalRequestResource', 'ActivityResource', 'CustomerNotificationResource',
        'PartnerNotificationResource', 'SendNotification', 'NotificationDeliveryResource', 'NotificationCampaignResource',
        'NotificationTemplateResource', 'NotificationCatalogPage', 'AppSettingResource',
    ];

    /** Menu yang boleh dilihat dan dipakai, tetapi tidak boleh ditambah atau diubah (harga dan master data). */
    public const READ_ONLY = [
        'FilmProductResource', 'MasterResepResource', 'BookingServiceTypeResource', 'FailurePartRuleResource', 'QcChecklistItemResource',
        'VehicleResource', 'StoreResource', 'VehicleGlassAreaResource', 'MasterDataCenter', 'ScrollCodeResource',
    ];

    /** Aksi yang tidak pernah diberikan: hapus permanen dan void. */
    public const BLOCKED_ACTIONS = ['delete', 'void'];

    public static function hidesMenu(string $resourceClass): bool
    {
        return in_array(class_basename($resourceClass), self::HIDDEN, true);
    }

    public static function blocksAction(string $resourceClass, string $action): bool
    {
        if (in_array($action, self::BLOCKED_ACTIONS, true)) {
            return true;
        }

        return in_array($action, ['create', 'update'], true)
            && in_array(class_basename($resourceClass), self::READ_ONLY, true);
    }
}
