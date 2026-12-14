<?php

class pb2bTenderPolicy
{
    public static function create(pb2bCompany $company): bool
    {
        return $company->isBuyer();
    }

    public static function view(pb2bTender $tender, pb2bCompany $company): bool
    {
        return self::ownsActive($tender, $company);
    }

    public static function update(pb2bTender $tender, pb2bCompany $company): bool
    {
        return self::ownsActive($tender, $company);
    }

    public static function publish(pb2bTender $tender, pb2bCompany $company): bool
    {
        return self::ownsActive($tender, $company);
    }

    public static function startReview(pb2bTender $tender, pb2bCompany $company): bool
    {
        return self::ownsActive($tender, $company);
    }

    /** Черновик выбора победителя: select all/positional, clear. Тип/статус — в Service. */
    public static function selectWinner(pb2bTender $tender, pb2bCompany $company): bool
    {
        return self::ownsActive($tender, $company);
    }

    /** Завершение выбора / finish-without → переходы статуса. */
    public static function completeWinner(pb2bTender $tender, pb2bCompany $company): bool
    {
        return self::ownsActive($tender, $company);
    }

    public static function replaceItems(pb2bTender $tender, pb2bCompany $company): bool
    {
        return self::update($tender, $company);
    }

    public static function replaceDocuments(pb2bTender $tender, pb2bCompany $company): bool
    {
        return self::update($tender, $company);
    }

    public static function uploadFile(pb2bTender $tender, pb2bCompany $company): bool
    {
        return self::update($tender, $company);
    }

    public static function viewAsSupplier(pb2bTender $tender, pb2bCompany $company, bool $has_invitation): bool
    {
        return self::viewSupplierData($tender->data, $company, $has_invitation);
    }

    public static function viewSupplierData(array $tender, pb2bCompany $company, bool $has_invitation): bool
    {
        return (int) ($tender['organizer_company_id'] ?? 0) !== (int) $company->id
            && (empty($tender['is_private']) || $has_invitation);
    }

    public static function apply(pb2bTender $tender, pb2bCompany $company, bool $has_invitation): bool
    {
        return self::viewAsSupplier($tender, $company, $has_invitation);
    }

    private static function ownsActive(pb2bTender $tender, pb2bCompany $company): bool
    {
        if ((int) $company->id <= 0) {
            return false;
        }
        if ((int) ($tender->data['organizer_company_id'] ?? 0) !== (int) $company->id) {
            return false;
        }
        if (!empty($tender->data['is_deleted'])) {
            return false;
        }

        return true;
    }
}
