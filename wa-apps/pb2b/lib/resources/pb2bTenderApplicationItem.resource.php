<?php

class pb2bTenderApplicationItemResource extends pb2bBaseJsonResource
{
    public function toArray(): array
    {
        $row = self::waproRow($this->resource);
        $qty = $row['qty'] ?? null;
        $price = $row['price_per_unit'] ?? null;

        return array(
            'id' => (int) ($row['id'] ?? 0),
            'application_id' => (int) ($row['application_id'] ?? 0),
            'tender_item_id' => (int) ($row['tender_item_id'] ?? 0),
            'name' => (string) ($row['name'] ?? ''),
            'qty' => $qty,
            'unit' => $row['unit'] ?? null,
            'vat_rate' => $row['vat_rate'] ?? null,
            'sort' => (int) ($row['sort'] ?? 0),
            'price_per_unit' => $price,
            'comment' => $row['comment'] ?? null,
            'amount' => $qty !== null && $qty !== '' && $price !== null && $price !== ''
                ? round((float) $qty * (float) $price, 2)
                : null,
        );
    }

    /**
     * @param object|array|null $resource
     * @return array<string, mixed>
     */
    public static function waproRow(object|array|null $resource): array
    {
        if (is_array($resource)) {
            return $resource;
        }
        if (!is_object($resource)) {
            return array();
        }
        $data = $resource->data;
        $row = is_array($data) ? $data : array();
        if (empty($row['id'])) {
            $id = (int) $resource->id;
            if ($id > 0) {
                $row['id'] = $id;
            }
        }

        return $row;
    }
}
