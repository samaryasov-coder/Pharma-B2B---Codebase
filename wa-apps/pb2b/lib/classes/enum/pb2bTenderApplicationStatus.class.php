<?php

enum pb2bTenderApplicationStatus: string
{
    case DRAFT = 'draft';
    case SUBMITTED = 'submitted';
    case ADMITTED = 'admitted';
    case REJECTED = 'rejected';
    case WITHDRAWN = 'withdrawn';

    public static function submittedStatuses(): array
    {
        return array(self::SUBMITTED->value, self::ADMITTED->value, self::REJECTED->value);
    }

    public function id(): int
    {
        return match ($this) {
            self::DRAFT => 1,
            self::SUBMITTED => 2,
            self::WITHDRAWN => 3,
            self::ADMITTED => 4,
            self::REJECTED => 5,
        };
    }

    public function name(): string
    {
        return match ($this) {
            self::DRAFT => 'Черновик',
            self::SUBMITTED => 'Подана',
            self::ADMITTED => 'Допущена',
            self::REJECTED => 'Отклонена',
            self::WITHDRAWN => 'Отозвана',
        };
    }

    public function type(): string
    {
        return match ($this) {
            self::DRAFT => 'info',
            self::SUBMITTED, self::ADMITTED => 'success',
            self::REJECTED, self::WITHDRAWN => 'error',
        };
    }
}
