<?php

readonly class pb2bTenderDto extends pb2bBaseDto
{
    /** Только create; в toSaveArray не попадает. */
    public int $type;

    public string $title;
    public int $is_private;
    public int $submission_form;
    public int $retendering_enabled;
    public int $itemized_enabled;
    public int $approval_required;
    public int $hide_initial_price;
    public int $hide_participants_count;
    public int $hide_participant_prices;
    public string $rank_prices_mode;
    public int $organizer_sees_names;
    public ?string $docs_end_at;
    public int $allow_analogues;
    public string $vat_mode;
    public int $auto_extend_no_offers;
    public int $auto_extend_on_change;
    public int $auto_extend_period_min;
    public int $min_step_enabled;
    public string $min_step_base;
    public string $min_step_type;
    public ?float $min_step_value;
    public int $only_price_reduction;
    public int $require_additional_docs;
    public string $additional_info;
    public string $additional_delivery_info;
    public int $past_prequal_tender_id;
    public ?string $start_at;
    public ?string $end_at;
    public ?string $opening_at;
    public string $currency;
    public string $payment_terms;
    public string $delivery_terms;
    public array $addresses;
    public int $primary_address_index;

    /** @var list<int> */
    public array $invitations;

    /** @var list<array<string,mixed>> */
    public array $criteria;

    /** @var list<array<string,mixed>> */
    public array $items;

    /** @var list<array<string,mixed>> */
    public array $documents;

    public array $classifiers;

    public function __construct(array $data = [])
    {
        if (array_key_exists('classifiers', $data)) {
            if ($data['classifiers'] === '') {
                $data['classifiers'] = array();
            }
            if (!is_array($data['classifiers'])) {
                throw new waException('Неверный формат списка классификаторов', pb2bHttpStatus::BAD_REQUEST);
            }
        }
        if (array_key_exists('invitations', $data)) {
            $data['invitations'] = self::normalizeInvitations($data['invitations']);
        }
        if (array_key_exists('criteria', $data)) {
            $data['criteria'] = self::normalizeCriteria($data['criteria']);
        }
        if (array_key_exists('items', $data)) {
            $data['items'] = self::normalizeItems($data['items']);
        }
        if (array_key_exists('documents', $data)) {
            $data['documents'] = self::normalizeDocuments($data['documents']);
        }
        if (($data['addresses'] ?? null) === '') {
            $data['addresses'] = array();
        }
        parent::__construct($data);
    }

    public function toSaveArray(): array
    {
        $row = $this->toArray();
        unset($row['type'], $row['invitations'], $row['criteria'], $row['items'], $row['documents'], $row['classifiers']);
        unset($row['addresses'], $row['primary_address_index']);

        return $row;
    }

    public function hasClassifiers(): bool
    {
        return $this->has('classifiers');
    }

    public function hasInvitations(): bool
    {
        return $this->has('invitations');
    }

    public function hasCriteria(): bool
    {
        return $this->has('criteria');
    }

    public function hasItems(): bool
    {
        return $this->has('items');
    }

    public function hasDocuments(): bool
    {
        return $this->has('documents');
    }

    public function hasAddresses(): bool
    {
        return $this->has('addresses');
    }

    private static function normalizeInvitations($raw): array
    {
        if ($raw === '') {
            return array();
        }
        if (!is_array($raw)) {
            throw new waException('Неверный формат списка приглашений', pb2bHttpStatus::BAD_REQUEST);
        }
        $ids = array();
        foreach ($raw as $item) {
            $value = is_array($item) ? ($item['supplier_company_id'] ?? $item['id'] ?? null) : $item;
            $id = filter_var($value, FILTER_VALIDATE_INT);
            if ($id === false || $id <= 0) {
                throw new waException('Неверный ID приглашённой компании', pb2bHttpStatus::BAD_REQUEST);
            }
            $ids[$id] = $id;
        }

        return array_values($ids);
    }

    /**
     * @param mixed $raw
     * @return list<array<string,mixed>>
     */
    private static function normalizeCriteria($raw): array
    {
        if ($raw === '') {
            return array();
        }
        if (!is_array($raw)) {
            throw new waException('Неверный формат списка критериев', pb2bHttpStatus::BAD_REQUEST);
        }
        $out = array();
        foreach ($raw as $row) {
            if (!is_array($row)) {
                throw new waException('Неверный формат критерия', pb2bHttpStatus::BAD_REQUEST);
            }
            $name = trim((string) ($row['name'] ?? ''));
            $type = trim((string) ($row['type'] ?? 'text'));
            $type = $type === 'non_price' || $type === '' ? 'text' : $type;
            $raw_id = $row['id'] ?? 0;
            $id = filter_var($raw_id, FILTER_VALIDATE_INT);
            if ($id === false || $id < 0) {
                throw new waException('Неверный ID критерия', pb2bHttpStatus::BAD_REQUEST);
            }
            $weight = null;
            if (array_key_exists('weight', $row) && $row['weight'] !== '' && $row['weight'] !== null) {
                $weight = (float) $row['weight'];
            }
            $out[] = array(
                'id' => $id,
                'name' => $name,
                'type' => $type,
                'description' => trim((string) ($row['description'] ?? '')),
                'is_mandatory' => !empty($row['is_mandatory']) || !empty($row['required']) ? 1 : 0,
                'confirmation_text' => $type === 'confirmation'
                    ? trim((string) ($row['confirmation_text'] ?? $row['confirmationText'] ?? ''))
                    : '',
                'sort' => count($out),
                'weight' => $weight,
            );
        }

        return $out;
    }

    /**
     * @param mixed $raw
     * @return list<array<string,mixed>>
     */
    private static function normalizeItems($raw): array
    {
        if ($raw === '') {
            return array();
        }
        if (!is_array($raw)) {
            throw new waException('Неверный формат списка позиций', pb2bHttpStatus::BAD_REQUEST);
        }
        $out = array();
        $sort = 0;
        foreach ($raw as $row) {
            if (!is_array($row)) {
                throw new waException('Неверный формат позиции', pb2bHttpStatus::BAD_REQUEST);
            }
            $id = filter_var($row['id'] ?? 0, FILTER_VALIDATE_INT);
            if ($id === false || $id < 0) {
                throw new waException('Неверный ID позиции', pb2bHttpStatus::BAD_REQUEST);
            }
            $name = trim((string) ($row['name'] ?? ''));
            $qty = $row['qty'] ?? $row['quantity'] ?? 0;
            if (!is_numeric($qty)) {
                throw new waException('Количество должно быть числом', pb2bHttpStatus::BAD_REQUEST);
            }
            $qty = (float) $qty;
            $file_link_id = (int) ($row['file_link_id'] ?? 0);
            $max_price = null;
            if (array_key_exists('price_without_vat', $row) && $row['price_without_vat'] !== '' && $row['price_without_vat'] !== null) {
                $max_price = (float) $row['price_without_vat'];
            } elseif (array_key_exists('priceWithoutVat', $row) && $row['priceWithoutVat'] !== '' && $row['priceWithoutVat'] !== null) {
                $max_price = (float) $row['priceWithoutVat'];
            }
            $out[] = array(
                'id' => $id,
                'name' => $name,
                'qty' => $qty,
                'unit' => trim((string) ($row['unit'] ?? '')),
                'price_without_vat' => $max_price,
                'vat_rate' => trim((string) ($row['vat_rate'] ?? $row['vatRate'] ?? '')),
                'delivery_place' => trim((string) ($row['delivery_place'] ?? $row['deliveryPlace'] ?? '')),
                'comment' => trim((string) ($row['comment'] ?? '')),
                'file_link_id' => $file_link_id > 0 ? $file_link_id : null,
                'sort' => array_key_exists('sort', $row) ? (int) $row['sort'] : $sort,
            );
            $sort++;
        }

        return $out;
    }

    /**
     * @param mixed $raw
     * @return list<array<string,mixed>>
     */
    private static function normalizeDocuments($raw): array
    {
        if ($raw === '') {
            return array();
        }
        if (!is_array($raw)) {
            throw new waException('Неверный формат списка документов', pb2bHttpStatus::BAD_REQUEST);
        }
        $out = array();
        $sort = 0;
        foreach ($raw as $row) {
            if (!is_array($row)) {
                throw new waException('Неверный формат документа', pb2bHttpStatus::BAD_REQUEST);
            }
            $id = filter_var($row['id'] ?? 0, FILTER_VALIDATE_INT);
            if ($id === false || $id < 0) {
                throw new waException('Неверный ID документа', pb2bHttpStatus::BAD_REQUEST);
            }
            $file_link_id = (int) ($row['file_link_id'] ?? 0);
            $out[] = array(
                'id' => $id,
                'kind' => trim((string) ($row['kind'] ?? '')),
                'name' => trim((string) ($row['name'] ?? '')),
                'description' => trim((string) ($row['description'] ?? '')),
                'is_required' => !empty($row['is_required']) || !empty($row['isRequired']) ? 1 : 0,
                'file_link_id' => $file_link_id > 0 ? $file_link_id : null,
                'sort' => array_key_exists('sort', $row) ? (int) $row['sort'] : $sort,
            );
            $sort++;
        }

        return $out;
    }
}
