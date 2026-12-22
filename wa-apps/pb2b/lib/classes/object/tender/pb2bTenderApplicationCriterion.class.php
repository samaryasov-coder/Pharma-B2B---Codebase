<?php

class pb2bTenderApplicationCriterion extends pb2bWaproObject
{
    public function __construct(?int $id = null)
    {
        $this->class_name = 'tender_application_criterion';
        $this->model = new pb2bTenderApplicationCriterionModel();
        parent::__construct($id);
    }

    public function isFilled(string $type): bool
    {
        $value = trim((string) ($this->data['value'] ?? ''));
        if ($type === 'text') return $value !== '';
        if ($type === 'date') {
            list($valid, $normalized) = pb2bWaproHelper::normalizeDatetimeValueForMysql($value);
            return $valid && $normalized === $value . ' 00:00:00';
        }
        if ($type === 'confirmation') return !empty($this->data['confirmed']);
        if ($type === 'file') return !empty($this->data['file_link_id']);
        return true;
    }

    protected function preSave(array &$data): array
    {
        $type = (string) ($data['_criterion_type'] ?? '');
        unset($data['_criterion_type']);
        $value = trim((string) ($data['value'] ?? ''));
        if ($type === 'date' && $value !== '') {
            list($valid_date, $normalized_date) = pb2bWaproHelper::normalizeDatetimeValueForMysql($value);
            if (!$valid_date || $normalized_date !== $value . ' 00:00:00') {
                throw new waException('Укажите дату в формате ГГГГ-ММ-ДД', pb2bHttpStatus::BAD_REQUEST);
            }
        }

        $data['value'] = in_array($type, array('text', 'date'), true) ? $value : null;
        $data['file_link_id'] = $type === 'file' ? ($data['file_link_id'] ?? null) : null;
        $data['confirmed'] = $type === 'confirmation' && !empty($data['confirmed']) ? 1 : 0;
        $data['application_id'] = (int) ($data['application_id'] ?? 0);
        $data['criterion_id'] = (int) ($data['criterion_id'] ?? 0);
        $file_link_id = (int) ($data['file_link_id'] ?? 0);
        $data['file_link_id'] = $file_link_id > 0 ? $file_link_id : null;
        $value = trim((string) ($data['value'] ?? ''));
        $data['value'] = $value !== '' ? $value : null;

        if ($data['application_id'] <= 0) return array('error' => true, 'message' => 'Не указана заявка');
        if ($data['criterion_id'] <= 0) return array('error' => true, 'message' => 'Не указан критерий');

        $existing = $this->model->getByField(array(
            'application_id' => $data['application_id'],
            'criterion_id' => $data['criterion_id'],
        ));
        $existing_id = is_array($existing) ? (int) ($existing['id'] ?? 0) : 0;
        if ($existing_id > 0 && $existing_id !== (int) ($this->id ?? 0)) {
            return array('error' => true, 'message' => 'Ответ на этот критерий уже сохранён');
        }

        return parent::preSave($data);
    }
}
