<?php

class pb2bTenderApplicationResource extends pb2bBaseJsonResource
{
    private bool $include_prices = false;
    private bool $include_winner = false;

    /** @var list<object|array> */
    private array $items = array();

    /** @var list<object|array> */
    private array $documents = array();

    /** @var list<object|array> */
    private array $criteria = array();

    protected array $casts = array(
        'int' => array('id', 'tender_id', 'supplier_company_id'),
        'string' => array('submitted_at', 'withdrawn_at', 'create_datetime', 'update_datetime'),
    );

    public function withPrices(bool $include = true): static
    {
        $this->include_prices = $include;

        return $this;
    }

    public function withWinnerFlags(bool $include = true): static
    {
        $this->include_winner = $include;

        return $this;
    }

    /**
     * @param list<object|array> $items
     */
    public function withItems(array $items): static
    {
        $this->items = array_values($items);

        return $this;
    }

    /**
     * @param list<object|array> $documents
     */
    public function withDocuments(array $documents): static
    {
        $this->documents = array_values($documents);

        return $this;
    }

    /**
     * @param list<object|array> $criteria
     */
    public function withCriteria(array $criteria): static
    {
        $this->criteria = array_values($criteria);

        return $this;
    }

    /**
     * Организатор видит цены только после вскрытия.
     */
    public static function isBuyerPriceVisible(string $tender_status_code): bool
    {
        return pb2bTenderStatus::isBuyerPriceVisible($tender_status_code);
    }

    public function buyerOffer(pb2bTender $tender, pb2bCompany $supplier, array $notice_items, array $notice_criteria, array $notice_documents): array
    {
        $status = pb2bTenderStatus::tryFromId((int) $tender->data['status']);
        $prices_visible = pb2bTenderStatus::isBuyerPriceVisible($status?->value ?? '');
        $show_initial_price = empty($tender->data['hide_initial_price']);
        $criterion_fields = array_flip(array('id', 'name', 'title', 'type', 'is_mandatory'));
        $application = $this->resource;

        return array(
            'application' => $this
                ->withPrices($prices_visible && $application->isSubmitted())
                ->withWinnerFlags()
                ->additional(array('supplier' => array(
                    'name' => (string) ($supplier->data['name'] ?? ''),
                    'fullname' => trim($supplier->getFullName()),
                    'inn' => (string) ($supplier->data['inn'] ?? ''),
                    'address' => (string) ($supplier->data['jur_address'] ?? ''),
                    'phone' => (string) ($supplier->data['phone'] ?? ''),
                )))
                ->resolve(),
            'notice_items' => array_map(
                static fn(array $item): array => pb2bTenderItemResource::make($item)->withInitialPrice($show_initial_price)->resolve(),
                $notice_items
            ),
            'notice_documents' => pb2bTenderDocumentResource::collection($notice_documents),
            'notice_criteria' => array_map(
                static fn(array $criterion): array => array_intersect_key($criterion, $criterion_fields),
                array_values($notice_criteria)
            ),
            'prices_visible' => (int) $prices_visible,
        );
    }

    public function toArray(): array
    {
        $row = pb2bTenderApplicationItemResource::waproRow($this->resource);
        $status_code = trim((string) ($row['status'] ?? ''));
        $application_status = pb2bTenderApplicationStatus::tryFrom($status_code);
        $approval_code = trim((string) ($row['approval_status'] ?? ''));
        $qualification_code = trim((string) ($row['qualification_status'] ?? ''));
        $admission_code = trim((string) ($row['admission_status'] ?? ''));

        $out = array(
            'id' => (int) ($row['id'] ?? 0),
            'tender_id' => (int) ($row['tender_id'] ?? 0),
            'supplier_company_id' => (int) ($row['supplier_company_id'] ?? 0),
            'status' => array(
                'id' => $application_status?->id() ?? 0,
                'code' => $status_code,
                'name' => $application_status?->name() ?? '',
                'tone' => $application_status?->type() ?? 'info',
            ),
            'criteria_completed' => !empty($row['criteria_status']) ? 1 : 0,
            'approval_status' => self::codePayload('tender_application_approval_statuses', $approval_code),
            'qualification_status' => self::codePayload('tender_application_qualification_statuses', $qualification_code),
            'admission_status' => self::codePayload('tender_application_admission_statuses', $admission_code),
            'approval_comment' => $row['approval_comment'] ?? null,
            'qualification_comment' => $row['qualification_comment'] ?? null,
            'admission_comment' => $row['admission_comment'] ?? null,
            'submitted_at' => $row['submitted_at'] ?? null,
            'withdrawn_at' => $row['withdrawn_at'] ?? null,
            'create_datetime' => $row['create_datetime'] ?? null,
            'update_datetime' => $row['update_datetime'] ?? null,
            'prices_visible' => $this->include_prices ? 1 : 0,
            'items' => $this->mapItems(),
            'documents' => pb2bTenderApplicationDocumentResource::collection($this->documents),
            'criteria' => pb2bTenderApplicationCriterionResource::collection($this->criteria),
        );
        if ($this->include_winner) {
            $out['is_winner'] = !empty($row['is_winner']) ? 1 : 0;
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function mapItems(): array
    {
        $out = array();
        foreach ($this->items as $item) {
            $row = pb2bTenderApplicationItemResource::waproRow($item);
            $data = (new pb2bTenderApplicationItemResource($row))->resolve();
            if (!$this->include_prices) {
                unset($data['price_per_unit'], $data['comment'], $data['amount']);
            }
            if ($this->include_winner) {
                $data['is_winner'] = !empty($row['is_winner']) ? 1 : 0;
            }
            $out[] = $data;
        }

        return $out;
    }

    /**
     * @return array{id: int, code: string, name: string}
     */
    private static function codePayload(string $option, string $code): array
    {
        $row = pb2bWaproHelper::getConfigOption($option, 'code')[$code] ?? array();
        $tone = $row['tone'] ?? null;

        $status = array(
            'id' => (int) ($row['id'] ?? 0),
            'code' => $code,
            'name' => (string) ($row['name'] ?? ''),
        );
        if ($tone !== null) {
            $status['tone'] = (string) $tone;
        }

        return $status;
    }
}
