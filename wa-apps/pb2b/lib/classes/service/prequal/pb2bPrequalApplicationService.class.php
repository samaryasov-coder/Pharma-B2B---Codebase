<?php

class pb2bPrequalApplicationService
{
    public function downloadDocumentsFromBuyer(int $id, int $application_id, pb2bCompany $company): void
    {
        $prequal = (new pb2bPrequalService())->getFromBuyer($id, $company);
        $application = new pb2bPrequalApplication($application_id);
        if (!$application->id || (int) $application->data['prequal_id'] !== (int) $prequal->id) throw new waException('Заявка ПК не найдена', pb2bHttpStatus::NOT_FOUND);
        $ids = array_values(array_filter(array_map('intval', array_column($application->getDocuments(), 'file_link_id'))));
        if (!$ids) throw new waException('Документы заявки не найдены', pb2bHttpStatus::NOT_FOUND);

        $links = (new pb2bFileLinkCollection())->getByIds(array_values(array_unique($ids)));
        foreach ($ids as $file_link_id) {
            $link = $links[$file_link_id] ?? null;
            if (!$link || empty($link['stored_file_id']) || (int) $link['owner_company_id'] !== (int) $application->data['supplier_company_id']) throw new waException('Файл заявки не найден', pb2bHttpStatus::NOT_FOUND);
            if (!pb2bStorage::disk($link['storage_disk'])->exists($link['storage_path'])) throw new waException('Файл заявки не найден', pb2bHttpStatus::NOT_FOUND);
        }

        $zip_path = tempnam(sys_get_temp_dir(), 'pb2b_docs_');
        if ($zip_path === false) throw new waException('Не удалось создать архив документов', pb2bHttpStatus::INTERNAL_SERVER_ERROR);
        try {
            $zip = new ZipArchive();
            if ($zip->open($zip_path, ZipArchive::OVERWRITE) !== true) throw new waException('Не удалось создать архив документов', pb2bHttpStatus::INTERNAL_SERVER_ERROR);
            $names = array();
            foreach ($ids as $file_link_id) {
                $link = $links[$file_link_id];
                $filename = basename(str_replace('\\', '/', $link['filename']));
                $name = $filename;
                $index = 2;
                while (isset($names[$name])) $name = $index++ . '_' . $filename;
                $names[$name] = true;
                $path = pb2bStorage::disk($link['storage_disk'])->path($link['storage_path']);
                if (!$zip->addFile($path, $name)) {
                    $zip->close();
                    throw new waException('Не удалось добавить документ в архив', pb2bHttpStatus::INTERNAL_SERVER_ERROR);
                }
            }
            if (!$zip->close()) throw new waException('Не удалось сохранить архив документов', pb2bHttpStatus::INTERNAL_SERVER_ERROR);
            waFiles::readFile($zip_path, 'Документы заявки ' . $application_id . '.zip', false);
        } finally {
            if (is_file($zip_path)) unlink($zip_path);
        }
    }

    public function downloadDocumentFromBuyer(int $id, int $application_id, int $document_id, pb2bCompany $company): void
    {
        $prequal = (new pb2bPrequalService())->getFromBuyer($id, $company);
        $application = new pb2bPrequalApplication($application_id);
        if (!$application->id || (int) $application->data['prequal_id'] !== (int) $prequal->id) throw new waException('Заявка ПК не найдена', pb2bHttpStatus::NOT_FOUND);

        foreach ($application->getDocuments() as $document) {
            if ((int) $document['id'] !== $document_id) continue;
            $link = new pb2bFileLink((int) ($document['file_link_id'] ?? 0));
            $file = $link->id ? $link->getFile() : null;
            if (!$file || (int) ($link->data['owner_company_id'] ?? 0) !== (int) $application->data['supplier_company_id']) throw new waException('Файл заявки не найден', pb2bHttpStatus::NOT_FOUND);
            $disk = pb2bStorage::disk($file->data['storage_disk']);
            if (!$disk->exists($file->data['storage_path'])) throw new waException('Файл заявки не найден', pb2bHttpStatus::NOT_FOUND);
            waFiles::readFile($disk->path($file->data['storage_path']), basename(str_replace('\\', '/', $link->data['filename'])), false);
            return;
        }
        throw new waException('Документ заявки не найден', pb2bHttpStatus::NOT_FOUND);
    }

    public function submit(int $id, pb2bCompany $company, pb2bPrequalApplicationDto $dto, waContact $actor): pb2bPrequalApplication
    {
        $service = new pb2bPrequalService();
        $prequal = $service->getFromSupplier($id, $company);
        $model = new pb2bPrequalModel();
        $model->query('START TRANSACTION');

        try {
            $model->lockForUpdate($id);
            $prequal = $service->getFromSupplier($id, $company);
            if (!$prequal->canAcceptApplications()) throw new waException('Приём заявок закрыт', pb2bHttpStatus::CONFLICT);
            if ($prequal->getApplicationBySupplier((int) $company->id)) throw new waException('У компании уже есть заявка на эту процедуру', pb2bHttpStatus::CONFLICT);

            $items = $prequal->getItems();
            if (!$items) throw new waException('В процедуре нет предметов квалификации', pb2bHttpStatus::CONFLICT);

            $this->validateConsents($prequal, $dto);
            $storage = new pb2bFileStorageService();
            $uploads = $this->validateDocuments($prequal, $dto, $storage);

            $submitted_at = (new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow')))->format('Y-m-d H:i:s');
            $status = pb2bPrequalApplicationStatus::SUBMITTED->id();
            $application = new pb2bPrequalApplication();
            $result = $application->save(array(
                'prequal_id' => $id,
                'supplier_company_id' => (int) $company->id,
                'contact_id' => $actor->getId(),
                'status' => $status,
                'submitted_at' => $submitted_at,
            ));
            if (!empty($result['error']) || !$application->id) throw new waException('Не удалось сохранить заявку', pb2bHttpStatus::INTERNAL_SERVER_ERROR);

            $this->saveItems($application, $items);
            $this->saveDocuments($application, $uploads, $storage, $company, $id, $submitted_at);

            $result = (new pb2bPrequalApplicationHistory())->save(array(
                'application_id' => (int) $application->id,
                'action' => pb2bPrequalApplicationStatus::SUBMITTED->value,
                'status_to' => $status,
                'actor_contact_id' => $actor->getId(),
                'actor_company_id' => (int) $company->id,
                'data_json' => json_encode(array(
                    'audit_consent' => $dto->audit_consent === 1,
                    'samples_consent' => $dto->samples_consent === 1,
                    'info_consent' => $dto->info_consent === 1,
                ), JSON_THROW_ON_ERROR),
            ));
            if (!empty($result['error'])) throw new waException('Не удалось сохранить историю заявки', pb2bHttpStatus::INTERNAL_SERVER_ERROR);

            $model->query('COMMIT');
        } catch (Throwable $e) {
            $model->query('ROLLBACK');
            throw $e;
        }

        return $application;
    }

    public function decideFromBuyer(int $id, int $application_id, pb2bCompany $company, waContact $actor, string $outcome, string $comment): void
    {
        $decision = pb2bPrequalDecision::tryFrom($outcome);
        if ($decision !== pb2bPrequalDecision::PASSED && $decision !== pb2bPrequalDecision::FAILED) throw new waException('Укажите решение по заявке', pb2bHttpStatus::BAD_REQUEST);
        $comment = $decision === pb2bPrequalDecision::FAILED ? trim($comment) : null;
        if ($comment === '') throw new waException('Укажите причину отклонения', pb2bHttpStatus::BAD_REQUEST);

        $service = new pb2bPrequalService();
        $service->getFromBuyer($id, $company);
        $model = new pb2bPrequalModel();
        $model->query('START TRANSACTION');

        try {
            $model->lockForUpdate($id);
            $prequal = $service->getFromBuyer($id, $company);
            $application = new pb2bPrequalApplication($application_id);
            if (!$application->id || (int) $application->data['prequal_id'] !== $id) throw new waException('Заявка ПК не найдена', pb2bHttpStatus::NOT_FOUND);

            $status = (int) $application->data['status'];
            if (!$prequal->canReviewApplications() || !pb2bPrequalApplication::canDecideStatus($status)) throw new waException('Решение по этой заявке сейчас недоступно', pb2bHttpStatus::CONFLICT);
            $status_id = (new pb2bPrequalStatusService())->ensureReceptionStatus($prequal->data);
            if (pb2bPrequalStatus::tryFromId($status_id) !== pb2bPrequalStatus::REVIEW) throw new waException('Решение по этой заявке сейчас недоступно', pb2bHttpStatus::CONFLICT);
            $items = $application->getItems();
            if (!$items) throw new waException('В заявке нет предметов квалификации', pb2bHttpStatus::CONFLICT);

            $now = new DateTimeImmutable('now', new DateTimeZone('Europe/Moscow'));
            $months = (int) ($prequal->data['validity_months'] ?? 0);
            $decision_data = array(
                'decision' => $decision->id(),
                'decision_comment' => $comment,
                'decided_by_contact_id' => $actor->getId(),
                'decided_at' => $now->format('Y-m-d H:i:s'),
                'valid_until' => $decision === pb2bPrequalDecision::PASSED && $months > 0
                    ? $now->modify("+{$months} months")->format('Y-m-d H:i:s')
                    : null,
            );

            foreach ($items as $row) {
                $item = new pb2bPrequalApplicationItem((int) $row['id']);
                $result = $item->save($decision_data + array(
                    'application_id' => $application_id,
                    'prequal_item_id' => (int) $row['prequal_item_id'],
                ));
                if (!empty($result['error'])) throw new waException('Не удалось сохранить решение по предмету', pb2bHttpStatus::INTERNAL_SERVER_ERROR);
            }

            $decided = pb2bPrequalApplicationStatus::DECIDED->id();
            $result = $application->save(array(
                'status' => $decided,
                'prequal_id' => $id,
                'supplier_company_id' => (int) $application->data['supplier_company_id'],
                'contact_id' => (int) $application->data['contact_id'],
            ));
            if (!empty($result['error'])) throw new waException('Не удалось сохранить статус заявки', pb2bHttpStatus::INTERNAL_SERVER_ERROR);

            $result = (new pb2bPrequalApplicationHistory())->save(array(
                'application_id' => $application_id,
                'action' => $decision->value,
                'status_from' => $status,
                'status_to' => $decided,
                'actor_contact_id' => $actor->getId(),
                'actor_company_id' => (int) $company->id,
                'comment' => $comment,
            ));
            if (!empty($result['error'])) throw new waException('Не удалось сохранить историю заявки', pb2bHttpStatus::INTERNAL_SERVER_ERROR);

            $model->query('COMMIT');
        } catch (Throwable $e) {
            $model->query('ROLLBACK');
            throw $e;
        }
    }

    private function validateConsents(pb2bPrequal $prequal, pb2bPrequalApplicationDto $dto): void
    {
        if (!empty($prequal->data['requires_audit']) && $dto->audit_consent !== 1) {
            throw new waException('Подтвердите согласие на аудит', pb2bHttpStatus::BAD_REQUEST);
        }
        if (!empty($prequal->data['requires_samples']) && $dto->samples_consent !== 1) {
            throw new waException('Подтвердите согласие на отправку образцов', pb2bHttpStatus::BAD_REQUEST);
        }
        if ($dto->info_consent !== 1) {
            throw new waException('Подтвердите согласие на получение информационных сообщений', pb2bHttpStatus::BAD_REQUEST);
        }
    }

    private function validateDocuments(pb2bPrequal $prequal, pb2bPrequalApplicationDto $dto, pb2bFileStorageService $storage): array
    {
        $requirements = array_column($prequal->getDocuments(pb2bPrequalDocument::KIND_REQUIREMENT), null, 'id');
        $uploads = array();

        foreach ($dto->documents as $document_id => $file) {
            if (!isset($requirements[$document_id])) throw new waException('Документ не относится к требованиям этой процедуры', pb2bHttpStatus::BAD_REQUEST);
            if ($file->error_code === UPLOAD_ERR_NO_FILE) continue;
            $storage->validateDocumentUpload($file);
            $uploads[$document_id] = $file;
        }

        foreach ($requirements as $document_id => $document) {
            if (!empty($document['is_required']) && !isset($uploads[$document_id])) {
                throw new waException('Загрузите обязательный документ «' . $document['name'] . '»', pb2bHttpStatus::BAD_REQUEST);
            }
        }

        return $uploads;
    }

    private function saveItems(pb2bPrequalApplication $application, array $items): void
    {
        foreach ($items as $item) {
            $result = (new pb2bPrequalApplicationItem())->save(array(
                'application_id' => (int) $application->id,
                'prequal_item_id' => (int) $item['id'],
            ));
            if (!empty($result['error'])) throw new waException('Не удалось сохранить предмет заявки', pb2bHttpStatus::INTERNAL_SERVER_ERROR);
        }
    }

    private function saveDocuments(pb2bPrequalApplication $application, array $uploads, pb2bFileStorageService $storage, pb2bCompany $company, int $id, string $submitted_at): void
    {
        foreach ($uploads as $document_id => $file) {
            $link = $storage->saveFileAndCreateLink($file, 'prequal', (int) $company->id, array(
                'purpose' => 'prequal_application_document',
                'prequal_id' => $id,
                'application_id' => (int) $application->id,
            ));
            $result = (new pb2bPrequalApplicationDocument())->save(array(
                'application_id' => (int) $application->id,
                'prequal_document_id' => $document_id,
                'file_link_id' => (int) $link->id,
                'status' => pb2bPrequalApplicationDocumentStatus::UPLOADED->id(),
                'uploaded_at' => $submitted_at,
            ));
            if (!empty($result['error'])) throw new waException('Не удалось сохранить документ заявки', pb2bHttpStatus::INTERNAL_SERVER_ERROR);
        }
    }
}
