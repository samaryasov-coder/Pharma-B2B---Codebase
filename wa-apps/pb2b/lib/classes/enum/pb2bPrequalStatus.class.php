<?php

enum pb2bPrequalStatus: string
{
    case DRAFT = 'draft';
    case PUBLISHED = 'published';
    case REVIEW = 'review';
    case COMPLETED = 'completed';
    case ARCHIVED = 'archived';
    case CANCELLED = 'cancelled';
    case SUSPENDED = 'suspended';

    public static function tryFromId(int $id): ?self
    {
        $statuses = (array) pb2bWaproHelper::getConfigOption('prequal_statuses', 'id');
        return self::tryFrom((string) ($statuses[$id]['code'] ?? ''));
    }

    public static function supplierVisibleIds(): array
    {
        $statuses = array_filter(self::cases(), static fn(self $status): bool => $status !== self::DRAFT);
        $ids = array_map(static fn(self $status): int => $status->id(), $statuses);

        return array_values(array_filter($ids, static fn(int $id): bool => $id > 0));
    }

    public function id(): int
    {
        $statuses = (array) pb2bWaproHelper::getConfigOption('prequal_statuses', 'code');

        return (int) ($statuses[$this->value]['id'] ?? 0);
    }
}
