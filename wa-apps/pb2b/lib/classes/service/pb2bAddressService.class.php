<?php

class pb2bAddressService extends pb2bBaseService
{
    public function saveAddresses(string $entity_type, int $entity_id, array $rows): array
    {
        $collection = new pb2bAddressCollection(array('col' => array(
            'entity_type' => array('value' => $entity_type),
            'entity_id' => array('value' => $entity_id),
        )));
        $existing = $collection->getCollection(array('key' => false));
        $remaining = array_fill_keys(array_column($existing, 'id'), true);
        $fields = pb2bWaproHelper::getFields('address');
        $addresses = array();

        foreach ($rows as $index => $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id && !isset($remaining[$id])) {
                throw new waException('Адрес не принадлежит объекту или указан несколько раз', pb2bHttpStatus::BAD_REQUEST);
            }

            $address = new pb2bAddress($id ?: null);
            $data = array_intersect_key($row, $fields);
            $data['entity_type'] = $entity_type;
            $data['entity_id'] = $entity_id;
            $result = $address->save($data);
            if (!empty($result['error'])) {
                throw new waException((string) $result['message'], pb2bHttpStatus::BAD_REQUEST);
            }
            if (!$address->id) {
                throw new waException('Не удалось сохранить адрес', pb2bHttpStatus::INTERNAL_SERVER_ERROR);
            }
            $addresses[$index] = $address;
            unset($remaining[$address->id]);
        }

        foreach (array_keys($remaining) as $id) {
            $address = new pb2bAddress((int) $id);
            $result = $address->delete();
            if (!empty($result['error'])) {
                throw new waException((string) $result['message'], pb2bHttpStatus::BAD_REQUEST);
            }
        }

        return $addresses;
    }
}
