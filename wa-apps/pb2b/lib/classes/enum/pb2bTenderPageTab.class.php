<?php

enum pb2bTenderPageTab: string
{
    case TENDER_INFO = 'tenderInfo';
    case REQUESTED_DOCUMENTS = 'requestedDocuments';
    case OVERVIEW = 'overview';
    case QUESTIONS = 'questions';
    case PARTICIPANTS = 'participants';
    case EVALUATION = 'evaluation';
    case RESULTS = 'results';
    case NOTICE = 'notice';
    case LOTS = 'lots';
    case DOCUMENTS = 'documents';
    case CRITERIA = 'criteria';
    case APPROVAL = 'approval';
    case PROCUREMENT_DOCS = 'procurementDocs';
    case POSITIONS = 'positions';

    public function label(): string
    {
        return match ($this) {
            self::TENDER_INFO => 'Информация о тендере',
            self::REQUESTED_DOCUMENTS => 'Отправленные документы',
            self::OVERVIEW => 'Обзор',
            self::QUESTIONS => 'Вопросы',
            self::PARTICIPANTS => 'Участники',
            self::EVALUATION => 'Оценка',
            self::RESULTS => 'Результаты',
            self::NOTICE => 'Извещение',
            self::LOTS => 'Лоты',
            self::DOCUMENTS => 'Документы',
            self::CRITERIA => 'Неценовые критерии',
            self::APPROVAL => 'Одобрение поставщика',
            self::PROCUREMENT_DOCS => 'Закупочная документация',
            self::POSITIONS => 'Позиции',
        };
    }

    public function toArray(
        ?bool $active = null,
        ?bool $disabled = null,
        ?string $title = null,
        ?int $count = null
    ): array
    {
        $tab = array(
            'id' => $this->value,
            'label' => $this->label(),
        );
        if ($active !== null) {
            $tab['active'] = $active;
        }
        if ($disabled !== null) {
            $tab['disabled'] = $disabled;
        }
        if ($title !== null) {
            $tab['title'] = $title;
        }
        if ($count !== null) {
            $tab['count'] = $count;
        }

        return $tab;
    }

    public static function buyerTender(): array
    {
        return array(
            self::OVERVIEW->toArray(true),
            self::QUESTIONS->toArray(true),
            self::PARTICIPANTS->toArray(),
            self::EVALUATION->toArray(null, false),
            self::RESULTS->toArray(),
        );
    }

    public static function buyerPrequal(): array
    {
        return array(
            self::OVERVIEW->toArray(true),
            self::QUESTIONS->toArray(),
            self::RESULTS->toArray(),
        );
    }

    public static function buyerApplication(bool $approval_required = false): array
    {
        $tabs = array(
            self::NOTICE->toArray(),
            self::LOTS->toArray(true),
            self::DOCUMENTS->toArray(),
            self::CRITERIA->toArray(),
        );
        if ($approval_required) $tabs[] = self::APPROVAL->toArray();

        return $tabs;
    }

    public static function supplierApplication(): array
    {
        return array(
            self::TENDER_INFO->supplierApplicationTab(true),
            self::POSITIONS->supplierApplicationTab(),
            self::REQUESTED_DOCUMENTS->supplierApplicationTab(),
            self::CRITERIA->supplierApplicationTab(),
        );
    }

    private function supplierApplicationTab(bool $active = false): array
    {
        $template = match ($this) {
            self::TENDER_INFO => 'html/cabinet/supplier/tender/partials/tender-application/tender-application-notice.html',
            self::POSITIONS => 'html/cabinet/supplier/tender/partials/tender-application/tender-application-positions.html',
            self::REQUESTED_DOCUMENTS => 'html/cabinet/supplier/tender/partials/tender-application/tender-application-documents.html',
            self::CRITERIA => 'html/cabinet/supplier/tender/partials/tender-application/tender-application-criteria.html',
            default => null,
        };

        return array_merge(
            $this->toArray(active: $active, disabled: $template === null),
            array('template' => $template)
        );
    }

    public static function supplierTender(int $items_count, int $documents_count): array
    {
        return array(
            self::NOTICE->toArray(true),
            self::PROCUREMENT_DOCS->toArray(),
            self::POSITIONS->toArray(count: $items_count),
            self::DOCUMENTS->toArray(count: $documents_count),
            self::QUESTIONS->toArray(),
            self::CRITERIA->toArray(),
        );
    }
}
