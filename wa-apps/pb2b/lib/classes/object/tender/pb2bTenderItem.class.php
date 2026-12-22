<?php

class pb2bTenderItem extends pb2bWaproObject
{
    public function __construct(?int $id = null)
    {
        $this->class_name = 'tender_item';
        $this->model = new pb2bTenderItemModel();
        parent::__construct($id);
    }

    protected function preSave(array &$data): array
    {
        $data['tender_id'] = (int) ($data['tender_id'] ?? 0);
        $data['name'] = trim((string) ($data['name'] ?? ''));
        $data['qty'] = (float) ($data['qty'] ?? 0);
        $data['sort'] = (int) ($data['sort'] ?? 0);

        if ($data['tender_id'] <= 0) {
            return array('error' => true, 'message' => 'Не указан тендер');
        }
        if ($data['name'] === '') {
            return array('error' => true, 'message' => 'Укажите наименование позиции');
        }
        if ($data['qty'] <= 0) {
            return array('error' => true, 'message' => 'Количество должно быть больше нуля');
        }

        $price = $data['price_without_vat'] ?? null;
        $rate = trim((string) ($data['vat_rate'] ?? ''));
        if ($price === null || $price === '') {
            $data['price_with_vat'] = null;
            $data['total_price_without_vat'] = null;
            $data['vat_amount'] = null;
            $data['total_price_with_vat'] = null;
        } else {
            $price = (float) $price;
            $data['total_price_without_vat'] = round($price * $data['qty'], 2);
            $vat_rate = (float) str_replace(',', '.', $rate);
            $data['price_with_vat'] = round($price * (1 + $vat_rate / 100), 2);
            $data['vat_amount'] = round($data['total_price_without_vat'] * $vat_rate / 100, 2);
            $data['total_price_with_vat'] = round($data['total_price_without_vat'] + $data['vat_amount'], 2);
        }

        return parent::preSave($data);
    }
}
