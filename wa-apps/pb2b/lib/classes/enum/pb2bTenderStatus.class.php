<?php

enum pb2bTenderStatus: string
{
    case DRAFT = 'draft';
    case PUBLISHED = 'published';
    case OPENING_APPLICATIONS = 'opening_applications';
    case REVIEW_AND_ADMISSION = 'review_and_admission';
    case REBIDDING = 'rebidding';
    case AUCTION = 'auction';
    case EVALUATION = 'evaluation';
    case SUMMARIZING_RESULTS = 'summarizing_results';
    case CONTRACT_SIGNING = 'contract_signing';
    case ARCHIVED = 'archived';
    case CANCELLED = 'cancelled';
    case UNSUCCESSFUL = 'unsuccessful';
    case SUSPENDED = 'suspended';

    public static function reviewStartedStatuses(): array
    {
        return array(
            self::REVIEW_AND_ADMISSION,
            self::REBIDDING,
            self::AUCTION,
            self::EVALUATION,
            self::SUMMARIZING_RESULTS,
            self::CONTRACT_SIGNING,
            self::ARCHIVED,
        );
    }

    public static function tryFromId(int $id): ?self
    {
        $values = (array) pb2bWaproHelper::getConfigOption('tender_statuses', 'id');

        return self::tryFrom((string) ($values[$id]['code'] ?? ''));
    }

    public function name(): string
    {
        return pb2bWaproHelper::getConfigOption('tender_statuses', 'code')[$this->value]['name'] ?? '';
    }

    public function type(): string
    {
        return pb2bWaproHelper::getConfigOption('tender_statuses', 'code')[$this->value]['tone'] ?? 'info';
    }

    public function id(): int
    {
        $statuses = (array) pb2bWaproHelper::getConfigOption('tender_statuses', 'code');

        return (int) ($statuses[$this->value]['id'] ?? 0);
    }

    public static function isBuyerPriceVisible(string $code): bool
    {
        $status = self::tryFrom($code);

        return $status !== null && in_array($status, array(
            self::OPENING_APPLICATIONS,
            self::REVIEW_AND_ADMISSION,
            self::REBIDDING,
            self::AUCTION,
            self::EVALUATION,
            self::SUMMARIZING_RESULTS,
            self::CONTRACT_SIGNING,
            self::ARCHIVED,
        ), true);
    }

    public static function supplierVisibleIds(): array
    {
        $ids = array_map(static fn(self $status): int => $status->id(), self::supplierVisible());
        return array_values(array_filter($ids, static fn(int $id): bool => $id > 0));
    }

    private static function supplierVisible(): array
    {
        return array(
            self::PUBLISHED,
            self::OPENING_APPLICATIONS,
            self::REVIEW_AND_ADMISSION,
            self::REBIDDING,
            self::AUCTION,
            self::EVALUATION,
            self::SUMMARIZING_RESULTS,
            self::CONTRACT_SIGNING,
            self::ARCHIVED,
            self::SUSPENDED,
            self::UNSUCCESSFUL,
        );
    }

    public static function isSupplierParticipationClosed(string $code): bool
    {
        $status = self::tryFrom($code);

        return $status !== null && in_array($status, array(
            self::OPENING_APPLICATIONS,
            self::REVIEW_AND_ADMISSION,
            self::REBIDDING,
            self::AUCTION,
            self::EVALUATION,
            self::SUMMARIZING_RESULTS,
            self::CONTRACT_SIGNING,
            self::ARCHIVED,
            self::CANCELLED,
            self::UNSUCCESSFUL,
        ), true);
    }
}
