<?php
class pb2bDocflowRequestService extends pb2bBaseService
{
    public const FILE_DIR_NAME = 'docflow_request';
    protected pb2bDocflowTemplateModel $docflowTemplateModel;
    protected pb2bDocflowTemplateService $docflowTemplateService;
    protected pb2bFileStorageService $fileStorageService;

    private function getListByRole(string $role, int $company_id)
    {
        $collection = new pb2bDocflowRequestCollection("items.{$role}_company_id=$company_id");

        return $collection->getCollection([
            'key' => false,
            'select' => [
                'id' => null,
                'procedure_code' => null,
                'status' => null,
                'create_datetime' => null,
                'expires_datetime' => null,
                'reviewer_company_id' => null,
                'provider_company_id' => null,
            ],
        ]);
    }

    private function getReviewerCompanyWithAssert(int $company_id): pb2bCompany
    {
        $company = new pb2bCompany($company_id);
        if (!$company->id || !$company->isBuyer())
            throw new waException('Не найден инициатор запроса - компания-покупатель', pb2bHttpStatus::NOT_FOUND);

        return $company;
    }

    private function getProviderCompanyWithAssert(int $company_id): pb2bCompany
    {
        $company = new pb2bCompany($company_id);
        if (!$company->id || !$company->isSupplier())
            throw new waException('Не найдена компания-поставщик', pb2bHttpStatus::NOT_FOUND);

        return $company;
    }

    private function getRequestWithAssert(int $request_id): pb2bDocflowRequest
    {
        $request = new pb2bDocflowRequest($request_id);
        if (!$request->id)
            throw new waException('Не найден запрос', pb2bHttpStatus::NOT_FOUND);

        return $request;
    }

    public function getRequestItemWithAssert(int $request_item_id): pb2bDocflowRequestItem
    {
        $request_item = new pb2bDocflowRequestItem($request_item_id);
        if (!$request_item->id)
            throw new waException('Элемент запроса не найден', pb2bHttpStatus::NOT_FOUND);

        return $request_item;
    }

    private function checkItemsForUploadedWithAssert(pb2bDocflowRequest $request): void
    {
        $request_items = $request->getItems();
        foreach ($request_items as $request_item){
            if ($request_item->getStatus() !== pb2bDocflowRequestItemStatus::UPLOADED)
                throw new waException('Не все элементы запросов имеют загруженные документы');
        }
    }

    private function addItem(pb2bDocflowRequest $request, pb2bDocflowTemplateItem $template_item): pb2bDocflowRequestItem
    {
        $file_link = $template_item->getFileLink();
        $reviewer_file_link = $file_link ? $this->fileStorageService->cloneLink($file_link) : null;

        $request_item = new pb2bDocflowRequestItem();
        $result_save = $request_item->save([
            'request_id' => $request->id,
            'template_item_id' => (int) $template_item->id,
            'reviewer_name' => trim((string) ($template_item->data['name'] ?? '')),
            'reviewer_comment' => trim((string) ($template_item->data['comment'] ?? '')),
            'reviewer_file_link_id' => $reviewer_file_link?->id,
            'status' => pb2bDocflowRequestItemStatus::WAITING_PROVIDER->value,
            'status_datetime' => date('Y-m-d H:i:s'),
        ]);

        if ($result_save['error']){
            waLog::log($result_save, 'validate.log');
            throw new waException('Ошибка валидации элемента запроса', pb2bHttpStatus::BAD_REQUEST);
        }

        return $request_item;
    }



    public function __construct(){
        $this->docflowTemplateModel = new pb2bDocflowTemplateModel();
        $this->docflowTemplateService = new pb2bDocflowTemplateService();
        $this->fileStorageService = new pb2bFileStorageService();
    }


    /**
     * @throws waException
     */
    public function createFromReviewer(int $reviewer_company_id, int $provider_company_id, int $process_type, ?string $comment = null, ?array $template_item_ids = null): pb2bDocflowRequest
    {
        $reviewer_company = $this->getReviewerCompanyWithAssert($reviewer_company_id);
        $provider_company = $this->getProviderCompanyWithAssert($provider_company_id);
        return $this->createRequest($reviewer_company, $provider_company, $process_type, $reviewer_company, $comment, $template_item_ids);
    }

    public function getOrCreateApprovalFromProvider(pb2bCompany $provider, int $reviewer_company_id): pb2bDocflowRequest
    {
        $model = new pb2bCompanyModel();
        $model->query('START TRANSACTION');
        try {
            $model->lockById((int) $provider->id);
            $reviewer = $this->getReviewerCompanyWithAssert($reviewer_company_id);
            $request = $this->findApprovalRequest($provider, $reviewer, true);
            if (!$request) {
                $request = $this->createRequest($reviewer, $provider, 1, $provider);
            } elseif ($request->getStatus() === pb2bDocflowRequestStatus::WAITING_PROVIDER
                && !(new pb2bDocflowRequestItemsModel())->existsByField('request_id', $request->id)) {
                $template = $this->docflowTemplateService->getOrCreateTemplate(1, (int) $reviewer->id);
                if ($template && (int) $template->id === (int) $request->data['template_id']) {
                    foreach ($template->getItemsByCompanyType($provider->getType()) as $item)
                        $this->addItem($request, $item);
                }
            }
            $model->query('COMMIT');
            return $request;
        } catch (Throwable $e) {
            $model->query('ROLLBACK');
            throw $e;
        }
    }

    private function createRequest(pb2bCompany $reviewer_company, pb2bCompany $provider_company, int $process_type, pb2bCompany $initiator, ?string $comment = null, ?array $template_item_ids = null): pb2bDocflowRequest
    {
        if ($reviewer_company->id == $provider_company->id)
            throw new waException('Компания-инициатор и компания-получатель не могут совпадать', pb2bHttpStatus::BAD_REQUEST);

        $reviewer_template = $this->docflowTemplateService->getOrCreateTemplate($process_type, $reviewer_company->id);
        if (!$reviewer_template)
            throw new waException('Ошибка создания шаблона для компании-инициатора', pb2bHttpStatus::INTERNAL_SERVER_ERROR);

        $reviewer_template_items = $reviewer_template->getItemsByCompanyType($provider_company->getType());
        if (empty($reviewer_template_items)) {
            $message = $initiator === $provider_company
                ? 'Покупатель пока не добавил документы для одобрения.'
                : 'В шаблоне отсутствуют элементы для компании-поставщика';
            throw new waException($message, pb2bHttpStatus::NOT_FOUND);
        }

        if (!is_null($template_item_ids)){
            $template_item_ids = array_map('intval', $template_item_ids);
            $available_item_ids = array_map(static fn(pb2bDocflowTemplateItem $item) => (int) $item->id, $reviewer_template_items);
            $invalid_item_ids = array_diff($template_item_ids, $available_item_ids);

            if (!empty($invalid_item_ids))
                throw new waException(sprintf('Указанные элементы отсутствуют в шаблоне или недоступны для данного типа компании: %s', implode(', ', $invalid_item_ids)), pb2bHttpStatus::BAD_REQUEST);

            $reviewer_template_items = array_filter($reviewer_template_items, static fn(pb2bDocflowTemplateItem $item) => in_array((int) $item->id, $template_item_ids, true));
        }

        $request = new pb2bDocflowRequest();
        $result_save = $request->save([
            'process_type' => $process_type,
            'procedure_code' => (new pb2bProcedureCodeService())->issueForDocflowProcess($process_type),
            'reviewer_company_id' => (int) $reviewer_company->id,
            'provider_company_id' => (int) $provider_company->id,
            'template_id' => $reviewer_template->id,
            'status' => pb2bDocflowRequestStatus::WAITING_PROVIDER->value,
            'status_datetime' => date('Y-m-d H:i:s'),
            'comment' => trim((string) $comment) ?: null,
            'contact_id' => $initiator->getContact()?->getId(),
        ]);
        if (!empty($result_save['error']))
            throw new waException($result_save['message'] ?? 'Не удалось создать запрос', pb2bHttpStatus::BAD_REQUEST);

        $history = (new pb2bDocflowRequestHistory())->save(array(
            'request_id' => $request->id,
            'status_from' => null,
            'status_to' => $request->getStatus()->value,
        ));
        if (!empty($history['error'])) throw new waException($history['message'], pb2bHttpStatus::BAD_REQUEST);

        foreach ($reviewer_template_items as $item)
            $this->addItem($request, $item);

        return $request;
    }

    /**
     * @throws waException
     */
    public function cancelFromReviewer(int $request_id, int $reviewer_company_id): pb2bDocflowRequest
    {
        $request = $this->getRequestWithAssert($request_id);
        $reviewer_company = $this->getReviewerCompanyWithAssert($reviewer_company_id);

        if (!pb2bDocflowRequestPolicy::cancelFromReviewer($request, $reviewer_company))
            throw new waException('Запрос не доступен', pb2bHttpStatus::FORBIDDEN);

        if (!$request->canCancelFromReviewer())
            throw new waException('Запрос нельзя отменять в текущем статусе', pb2bHttpStatus::BAD_REQUEST);

        $request->applyCancel();

        return $request;
    }


    public function getRequestForReview(int $request_id, int $reviewer_company_id): pb2bDocflowRequest
    {
        $request = $this->getRequestWithAssert($request_id);
        $reviewer = $this->getReviewerCompanyWithAssert($reviewer_company_id);
        if (!pb2bDocflowRequestPolicy::approveFromReviewer($request, $reviewer))
            throw new waException('Запрос не доступен', pb2bHttpStatus::FORBIDDEN);
        if (!$request->canApproveFromReviewer())
            throw new waException('Запрос не ожидает проверки', pb2bHttpStatus::CONFLICT);

        return $request;
    }

    public function approveFromReviewer(int $request_id, int $reviewer_company_id): pb2bDocflowRequest
    {
        return $this->reviewRequest($request_id, $reviewer_company_id, null);
    }

    public function rejectFromReviewer(int $request_id, int $company_id, array $item_reasons): pb2bDocflowRequest
    {
        return $this->reviewRequest($request_id, $company_id, $item_reasons);
    }

    private function reviewRequest(int $request_id, int $reviewer_company_id, ?array $reasons): pb2bDocflowRequest
    {
        $model = new pb2bDocflowRequestModel();
        $model->query('START TRANSACTION');
        try {
            $model->lockById($request_id);
            $request = $this->getRequestForReview($request_id, $reviewer_company_id);
            if ($reasons === null) $request->applyApprove();
            else $request->applyRejection($reasons);
            $model->query('COMMIT');
            return $request;
        } catch (Throwable $e) {
            $model->query('ROLLBACK');
            throw $e;
        }
    }

    public function uploadItemFromProvider(int $request_item_id, waRequestFile $file, $provider_company_id, ?string $provider_comment = null): pb2bDocflowRequestItem
    {
        $request_item = $this->getRequestItemWithAssert($request_item_id);
        $company = $this->getProviderCompanyWithAssert($provider_company_id);

        if (!pb2bDocflowRequestItemPolicy::uploadFromProvider($request_item, $company))
            throw new waException('Элемент запроса не доступен', pb2bHttpStatus::FORBIDDEN);

        if (!$request_item->canUploadFromProvider())
            throw new waException('Элемент запроса нельзя загружать в текущем статусе', pb2bHttpStatus::BAD_REQUEST);

        if (!$file->uploaded())
            throw new waException('Файл элемента запроса не загружен', pb2bHttpStatus::BAD_REQUEST);

        $file_link = $this->fileStorageService->saveFileAndCreateLink($file, $this::FILE_DIR_NAME, $company->id);
        $request_item->applyUpload($file_link, $provider_comment);

        return $request_item;
    }


    public function submitFromProvider(int $request_id, int $provider_company_id): pb2bDocflowRequest
    {
        $request = $this->getRequestWithAssert($request_id);
        $provider_company = $this->getProviderCompanyWithAssert($provider_company_id);

        if (!pb2bDocflowRequestPolicy::submitFromProvider($request, $provider_company))
            throw new waException('Запрос не доступен', pb2bHttpStatus::FORBIDDEN);

        if (!$request->canSubmitFromProvider())
            throw new waException('Запрос нельзя отправлять в текущем статусе', pb2bHttpStatus::BAD_REQUEST);

        $this->checkItemsForUploadedWithAssert($request);

        $request->applySubmit();

        return $request;
    }


    public function revokeFromProvider(int $request_id, int $provider_company_id)
    {
        $request = $this->getRequestWithAssert($request_id);
        $provider_company = $this->getProviderCompanyWithAssert($provider_company_id);

        if (!pb2bDocflowRequestPolicy::revokeFromProvider($request, $provider_company))
            throw new waException('Запрос не доступен', pb2bHttpStatus::FORBIDDEN);

        if (!$request->canRevokeFromProvider())
            throw new waException('Запрос нельзя отзывать в текущем статусе', pb2bHttpStatus::BAD_REQUEST);

        $request->applyRevoke();

        return $request;
    }


    /**
     * @throws waException
     */
    public function downloadItemReviewerFile(int $request_item_id, int $company_id): void
    {
        $request_item = $this->getRequestItemWithAssert($request_item_id);
        $company = $this->getCompanyWithAssert($company_id);

        if (!pb2bDocflowRequestItemPolicy::downloadReviewerFile($request_item, $company))
            throw new waException('Файл шаблона в запросе не доступен', pb2bHttpStatus::FORBIDDEN);

        $file_link = $request_item->getReviewerFileLink();
        $file = $file_link?->getFile();
        if (!$file)
            throw new waException('Не удалось найти файл', pb2bHttpStatus::NOT_FOUND);

        $path = pb2bStorage::disk($file->data['storage_disk'])->path($file->data['storage_path']);
        waFiles::readFile($path, $file_link->data['filename']);
    }


    // FIXME: Удаляет заявку, проверить доступы
    public function deleteRequest(int $request_id): bool
    {
        $request = $this->getRequestWithAssert($request_id);
        $request->delete();

        return true;
    }




    public function getListByReviewer(int $company_id)
    {
        return $this->getListByRole('reviewer', $company_id);
    }

    public function getListByProvider(int $company_id)
    {
        return $this->getListByRole('provider', $company_id);
    }

    public function getApprovalFromReviewer(pb2bCompany $reviewer, int $provider_company_id): ?pb2bDocflowRequest
    {
        $provider = $this->getProviderCompanyWithAssert($provider_company_id);
        return $this->findApprovalRequest($provider, $reviewer, true);
    }

    public function getApprovedFromProvider(int $provider_company_id, int $reviewer_company_id): ?pb2bDocflowRequest
    {
        $provider_company = $this->getProviderCompanyWithAssert($provider_company_id);
        $reviewer_company = $this->getReviewerCompanyWithAssert($reviewer_company_id);
        return $this->findApprovalRequest($provider_company, $reviewer_company);
    }

    private function findApprovalRequest(pb2bCompany $provider, pb2bCompany $reviewer, bool $include_pending = false): ?pb2bDocflowRequest
    {
        $statuses = array(pb2bDocflowRequestStatus::APPROVED->value);
        if ($include_pending) {
            $statuses[] = pb2bDocflowRequestStatus::WAITING_PROVIDER->value;
            $statuses[] = pb2bDocflowRequestStatus::WAITING_REVIEW->value;
            $statuses[] = pb2bDocflowRequestStatus::REJECTED->value;
        }
        $collection = new pb2bDocflowRequestCollection(array('items' => array(
            'provider_company_id' => array('value' => (int) $provider->id),
            'reviewer_company_id' => array('value' => (int) $reviewer->id),
            'process_type' => array('value' => 1),
            'status' => array('simile' => 'in', 'value' => $statuses),
        )));
        $requests = $collection->getCollection(array(
            'key' => false,
            'select' => array('id' => null, 'status' => null, 'expires_datetime' => null),
            'order' => array('id' => 'DESC'),
        ));
        $pending_id = null;
        foreach ($requests as $request) {
            if ($request['status'] !== pb2bDocflowRequestStatus::APPROVED->value) {
                $pending_id ??= (int) $request['id'];
                continue;
            }
            $expires = $request['expires_datetime'];
            if ($expires === null || $expires === '' || strtotime($expires) > time())
                return $this->getRequestWithAssert((int) $request['id']);
        }

        return $pending_id ? $this->getRequestWithAssert($pending_id) : null;
    }

    public function getItemList(int $request_id){
        $collection = new pb2bDocflowRequestCollection(
            "ItemsWithItems.id=$request_id&ItemsWithItems.process_type=1"
        );
        $rows = $collection->getCollection([
            'key' => false,
            'select' => [
                'id' => null,
                ['field' => 'id', 'table' => 'DRI', 'as' => 'item_id'],
                ['field' => 'status', 'table' => 'DRI', 'as' => 'item_status'],
                ['field' => 'reviewer_name', 'table' => 'DRI', 'as' => 'item_reviewer_name'],
                ['field' => 'reviewer_comment', 'table' => 'DRI', 'as' => 'item_reviewer_comment'],
                ['field' => 'provider_comment', 'table' => 'DRI', 'as' => 'item_provider_comment'],
                ['field' => 'reviewer_file_link_id', 'table' => 'DRI', 'as' => 'item_reviewer_file_link_id'],
                ['field' => 'provider_file_link_id', 'table' => 'DRI', 'as' => 'item_provider_file_link_id'],
            ],
        ]);

        return $rows;
    }
}
