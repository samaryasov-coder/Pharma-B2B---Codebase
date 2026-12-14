<?php

class pb2bPrequalStatusService
{
    public function ensureReceptionStatus(array $prequal): int
    {
        $status_id = (int) ($prequal['status'] ?? 0);
        $status = pb2bPrequalStatus::tryFromId($status_id);
        if ($status !== pb2bPrequalStatus::PUBLISHED) return $status_id;

        $now = (new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow')))->format('Y-m-d H:i:s');
        $end = (string) ($prequal['accept_end_datetime'] ?? '');
        if ($end === '' || $end > $now) return $status_id;

        $next_status = pb2bPrequalStatus::REVIEW;
        $next_status_id = $next_status->id();
        if ($next_status_id <= 0) throw new waException('Статус процедуры ПК не настроен', pb2bHttpStatus::INTERNAL_SERVER_ERROR);

        $model = new pb2bPrequalModel();
        $result = $model->updateByField(
            array('id' => (int) $prequal['id'], 'status' => $status_id),
            array('status' => $next_status_id)
        );
        if ($result === false) throw new waException('Не удалось обновить статус процедуры ПК', pb2bHttpStatus::INTERNAL_SERVER_ERROR);

        $current = $model->getById((int) $prequal['id']);
        return (int) ($current['status'] ?? $status_id);
    }

    public function publish(pb2bPrequal $prequal): array
    {
        $status_id = pb2bPrequalStatus::PUBLISHED->id();
        if ($status_id <= 0) throw new waException('Статус публикации ПК не настроен', pb2bHttpStatus::INTERNAL_SERVER_ERROR);

        return $prequal->save(array_merge($prequal->data, array(
            'status' => $status_id,
            'published_at' => ($prequal->data['published_at'] ?? null)
                ?: (new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow')))->format('Y-m-d H:i:s'),
        )));
    }

    public function complete(pb2bPrequal $prequal): array
    {
        return $prequal->save(array_merge($prequal->data, array(
            'status' => pb2bPrequalStatus::COMPLETED->id(),
        )));
    }
}
