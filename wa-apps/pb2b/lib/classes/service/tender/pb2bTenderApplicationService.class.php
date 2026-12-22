<?php

class pb2bTenderApplicationService extends pb2bBaseService
{
    public const FILE_DIR_NAME = 'tender_applications';

    protected pb2bTenderStatusService $statusService;
    protected pb2bFileStorageService $fileStorageService;

    public function __construct(
        ?pb2bTenderStatusService $statusService = null,
        ?pb2bFileStorageService $fileStorageService = null
    ) {
        $this->statusService = $statusService ?? new pb2bTenderStatusService();
        $this->fileStorageService = $fileStorageService ?? new pb2bFileStorageService();
    }
    
    // создание пустого шаблона 

    private function getApplicationWithAssert(int $application_id): pb2bTenderApplication
    {
        $application = new pb2bTenderApplication($application_id);
        if (!(int) $application->id)  throw new waException('Заявка не найдена', pb2bHttpStatus::NOT_FOUND);
        return $application;
    }
    
    private function createDraft(pb2bTender $tender, pb2bCompany $company, ?int $request_id = null): pb2bTenderApplication
    {
        $tender_row = $tender->data;
        $qualification_required = (int) ($tender_row['past_prequal_tender_id'] ?? 0) > 0;
        $application = new pb2bTenderApplication();
        $save = $application->save(array(
            'tender_id' => (int) $tender->id,
            'supplier_company_id' => (int) $company->id,
            'status' => pb2bTenderApplication::STATUS_DRAFT,
            'criteria_status' => $tender->hasCriteria() ? 0 : null,
            'docflow_request_id' => $request_id,
            'qualification_status' => $qualification_required ? 'pending' : 'not_required',
            'admission_status' => 'pending',
        ));
        if (!empty($save['error']) || !(int) $application->id) {
            throw new waException(
                (string) ($save['message'] ?? 'Не удалось создать заявку'),
                pb2bHttpStatus::BAD_REQUEST
            );
        }

        return $application;
    }
    
    // сохранение не ценовых критериев
    public function saveCriteriaFromSupplier(int $tender_id, pb2bCompany $company, array $answers): array
    {
        $tender = (new pb2bTenderService())->getTenderFromSupplier($tender_id, $company);
        $tender->assertApplicationOpen();
        $criteria = $tender->getCriteria();
        if (!$criteria) throw new waException('В тендере нет неценовых критериев', pb2bHttpStatus::NOT_FOUND);

        $application = $tender->getApplicationBySupplier((int) $company->id) ?? $this->createDraft($tender, $company);
        if (!pb2bTenderApplicationPolicy::update($application, $company)) throw new waException('Заявка не доступна', pb2bHttpStatus::FORBIDDEN);
        if (!$application->canEdit()) throw new waException('Заявку нельзя изменить в текущем состоянии', pb2bHttpStatus::CONFLICT);

        $this->assertApplicationFileLinks($application, array_column($answers, 'file_link_id'));

        $criteria_by_id = array_column($criteria, null, 'id');
        $remaining = array();
        foreach ($application->getCriteria() as $answer) $remaining[(int) $answer->data['criterion_id']] = $answer;
        $saved_answers = array();

        foreach ($answers as $row) {
            if (!is_array($row)) throw new waException('Некорректные данные заявки', pb2bHttpStatus::BAD_REQUEST);

            $criterion_id = (int) ($row['criterion_id'] ?? $row['id'] ?? 0);
            if (!isset($criteria_by_id[$criterion_id]) || isset($saved_answers[$criterion_id])) {
                throw new waException('Неизвестный или повторный критерий', pb2bHttpStatus::BAD_REQUEST);
            }

            $answer = $remaining[$criterion_id] ?? new pb2bTenderApplicationCriterion();
            $saved = $answer->save(array(
                'application_id' => (int) $application->id,
                'criterion_id' => $criterion_id,
                '_criterion_type' => $criteria_by_id[$criterion_id]['type'] ?? '',
                'value' => $row['value'] ?? null,
                'file_link_id' => $row['file_link_id'] ?? null,
                'confirmed' => $row['confirmed'] ?? null,
            ));
            if (!empty($saved['error'])) throw new waException((string) ($saved['message'] ?? 'Не удалось сохранить ответ на критерий'), pb2bHttpStatus::BAD_REQUEST);
            $saved_answers[$criterion_id] = $answer;
            unset($remaining[$criterion_id]);
        }

        foreach ($remaining as $answer) {
            $deleted = $answer->delete();
            if (!empty($deleted['error'])) 
                throw new waException((string) ($deleted['message'] ?? 'Не удалось удалить ответ на критерий'), pb2bHttpStatus::BAD_REQUEST);
        }

        foreach ($criteria as $criterion_row) {
            $criterion = new pb2bTenderCriterion((int) $criterion_row['id']);
            $answer = $saved_answers[(int) $criterion->id] ?? null;
            if (!$criterion->isSatisfiedBy($answer)) throw new waException('Заполните обязательные неценовые критерии', pb2bHttpStatus::BAD_REQUEST);
        }
        
        $saved = $application->markCriteriaCompleted();
        if (!empty($saved['error'])) throw new waException((string) ($saved['message'] ?? 'Не удалось отметить критерии заполненными'), pb2bHttpStatus::BAD_REQUEST);

        return $this->getParticipation($tender_id, $company);
    }

    // получаем все шаги в создании запроса на участие в тендере 
    public function getParticipation(int $tender_id, pb2bCompany $company): array
    {
        $tender = (new pb2bTenderService())->getTenderFromSupplier($tender_id, $company);
        $tender->assertApplicationOpen();
        $application = $tender->getApplicationBySupplier((int) $company->id);
        $has_criteria = $tender->hasCriteria();
        $approval_required = $tender->isApprovalRequired();
        $docflow_request = null;
        if ($approval_required) {
            $docflow_request = (new pb2bDocflowRequestService())->getApprovedFromProvider((int) $company->id, (int) $tender->data['organizer_company_id']);
        }

        $steps = array();
        $step = null;
        $number = 0;

        foreach (pb2bTenderParticipationStep::cases() as $stage) {
            $state = match ($stage) {
                pb2bTenderParticipationStep::CRITERIA => array(
                    'required' => $has_criteria,
                    'completed' => $has_criteria ? ($application?->isCriteriaStepCompleted() ?? false) : null,
                ),
                pb2bTenderParticipationStep::APPROVAL => array(
                    'required' => $approval_required,
                    'completed' => $approval_required ? $docflow_request !== null : null,
                ),
                pb2bTenderParticipationStep::PROPOSAL => array(
                    'required' => true,
                    'completed' => ($application?->isSubmitted() ?? false),
                ),
                default => null,
            };
            if ($state === null) continue;

            $state['name'] = $stage->name();
            $state['number'] = $state['required'] ? ++$number : null;
            $steps[$stage->value] = $state;
            if ($state['required'] && !$state['completed']) $step ??= $stage->value;
        }

        return array(
            'steps' => $steps,
            'step' => $step ?? pb2bTenderParticipationStep::PROPOSAL->value,
            'tender_id' => (int) $tender->id,
            'back_url' => pb2bHelper::supplierTenderUrl($tender_id),
        );
    }

    // блок с критериями
    public function getParticipationCriteria(int $tender_id, pb2bCompany $company): array
    {
        $tender = (new pb2bTenderService())->getTenderFromSupplier($tender_id, $company);
        $tender->assertApplicationOpen();
        $application = $tender->getApplicationBySupplier((int) $company->id);
        $criteria = $tender->getCriteria();
        if (!$criteria) throw new waException('В тендере нет неценовых критериев', pb2bHttpStatus::NOT_FOUND);

        return array(
            'available' => true,
            'criteria' => $criteria,
            'answers' => $application ? $application->getCriteria() : array(),
            'application_id' => $application ? (int) $application->id : null,
            'can_edit' => !$application || $application->canEdit(),
        );
    }

    // блок с одобрением 
    public function getParticipationApproval(int $tender_id, pb2bCompany $company): array
    {
        $tender = (new pb2bTenderService())->getTenderFromSupplier($tender_id, $company);
        $tender->assertApplicationOpen();
        if (!$tender->isApprovalRequired()) throw new waException('В тендере не требуется одобрение покупателя', pb2bHttpStatus::NOT_FOUND);

        $application = $tender->getApplicationBySupplier((int) $company->id);

        if ($application && !$application->canEdit()) throw new waException('Заявку нельзя изменить в текущем статусе', pb2bHttpStatus::CONFLICT);

        $docflow = new pb2bDocflowRequestService();
        $request = $docflow->getOrCreateApprovalFromProvider(
            $company,
            (int) $tender->data['organizer_company_id']
        );

        if (!$application) {
            $application = $this->createDraft($tender, $company, (int) $request->id);
        } elseif ($application->canSubmit() && (int) ($application->data['docflow_request_id'] ?? 0) !== (int) $request->id) {
            $application->linkApprovalRequest($request);
        }

        return array(
            'available' => true,
            'application_id' => (int) $application->id,
            'request_id' => (int) $request->id,
            'approved' => $request->getStatus() === pb2bDocflowRequestStatus::APPROVED,
            'can_submit' => $request->canSubmitFromProvider(),
            'request_items' => $request->getApprovalItems($company),
        );
    }

    // блок с предквалом 
    public function getParticipationQualification(int $tender_id, pb2bCompany $company): array
    {
        throw new waException('Этап недоступен', pb2bHttpStatus::BAD_REQUEST);
    }

    // TODO переделать 
    private function isProposalAvailable(pb2bTender $tender, pb2bCompany $company, ?pb2bTenderApplication $application): bool
    {
        if ($application && !$application->canEdit()) return false;
        if ($tender->hasCriteria() && !$application?->isCriteriaStepCompleted()) return false;

        return !$tender->isApprovalRequired() || (new pb2bDocflowRequestService())->getApprovedFromProvider(
            (int) $company->id,
            (int) $tender->data['organizer_company_id']
        ) !== null;
    }

    // блок с позициями  
    public function getParticipationPositions(int $tender_id, pb2bCompany $company): array
    {
        $tender = (new pb2bTenderService())->getTenderFromSupplier($tender_id, $company);
        $tender->assertApplicationOpen();
        $application = $tender->getApplicationBySupplier((int) $company->id);
        if (!$this->isProposalAvailable($tender, $company, $application)) return array('available' => false);

        $requirements = $tender->getDocuments(pb2bTenderDocument::KIND_REQUIREMENT);
        $saved_documents = array_filter($application?->getDocuments() ?? array(), static fn(array $row): bool => !empty($row['file_link_id']));
        $saved_requirements = array_column($saved_documents, null, 'tender_document_id');
        $requires_documents = false;
        foreach ($requirements as $requirement) {
            if (!empty($requirement['is_required']) && !isset($saved_requirements[$requirement['id']])) {
                $requires_documents = true;
                break;
            }
        }

        return array(
            'available' => true,
            'allow_analogues' => !empty($tender->data['allow_analogues']),
            'requires_documents' => $requires_documents,
            'items' => $tender->getItems(!empty($tender->data['hide_initial_price'])),
            'saved_items' => $application?->getItems() ?? array(),
            'saved_documents' => array_values(array_intersect_key($saved_requirements, array_column($requirements, null, 'id'))),
        );
    }

    // блок с документами  
    public function getParticipationDocuments(int $tender_id, pb2bCompany $company): array
    {
        $tender = (new pb2bTenderService())->getTenderFromSupplier($tender_id, $company);
        $tender->assertApplicationOpen();
        $application = $tender->getApplicationBySupplier((int) $company->id);
        if (!$this->isProposalAvailable($tender, $company, $application)) return array('available' => false);

        return array(
            'available' => true,
            'documents' => $tender->getDocuments(pb2bTenderDocument::KIND_REQUIREMENT),
            'saved_documents' => $application?->getDocuments() ?? array(),
        );
    }

    public function canAccessProposal(?pb2bTenderApplication $application, pb2bTender $tender): bool
    {
        if (!$application) return false;
        $criteria = $tender->getCriteria();
        return (!$criteria || $application->isCriteriaStepCompleted()) && $this->mandatoryCriteriaAnswered($application, $criteria, $application->getCriteria());
    }

    /**
     * @return array{
     *   proposal: bool,
     *   criteria_present: bool,
     *   criteria_completed: bool,
     *   approval_ok: bool,
     *   qualification_ok: bool,
     *   approval_status: string,
     *   qualification_status: string
     * }
     */
    private function gatePayload(?pb2bTenderApplication $application, pb2bTender $tender): array
    {
        $row = $application ? $application->data : array();
        $tender_row = $tender->data;
        $criteria = $tender->getCriteria();
        $has_mandatory = false;
        foreach ($criteria as $criterion) {
            if (!empty($criterion['is_mandatory'])) {
                $has_mandatory = true;
                break;
            }
        }
        $approval_required = !empty($tender_row['approval_required']);
        $approval_code = (string) ($row['approval_status'] ?? ($approval_required ? 'pending' : 'not_required'));
        $qualification_code = (string) ($row['qualification_status'] ?? 'not_required');
        $criteria_completed = $application && ($has_mandatory
            ? $this->mandatoryCriteriaAnswered($application, $criteria, $application->getCriteria())
            : $application->isCriteriaStepCompleted());
        $criteria_ok = !$has_mandatory || $criteria_completed;
        if ($approval_code === '' && !$approval_required) {
            $approval_code = 'not_required';
        }
        if ($qualification_code === '') {
            $qualification_code = 'not_required';
        }

        $approval_ok = !$approval_required || in_array($approval_code, array('approved', 'not_required'), true);

        return array(
            'proposal' => $criteria_ok && $approval_ok,
            'criteria_present' => (bool) $criteria,
            'criteria_completed' => !$criteria || $criteria_completed,
            'criteria_required' => $has_mandatory,
            'approval_ok' => $approval_ok,
            'approval_required' => $approval_required,
            'qualification_ok' => in_array($qualification_code, array('passed', 'not_required'), true),
            'qualification_required' => $qualification_code !== 'not_required',
            'approval_status' => $approval_code,
            'qualification_status' => $qualification_code,
        );
    }

    //переделал но ещё используется старыми функциями пример правльного варианта saveCriteriaFromSupplier
    private function mandatoryCriteriaAnswered(pb2bTenderApplication $application, array $criteria, array $answers): bool
    {
        $answers_by_criterion = array();
        $file_ids = array();
        foreach ($answers as $answer) {
            $answers_by_criterion[(int) $answer->data['criterion_id']] = $answer;
            if (!empty($answer->data['file_link_id'])) $file_ids[] = $answer->data['file_link_id'];
        }
        $links = $file_ids ? (new pb2bFileLinkCollection())->getByIds($file_ids) : array();
        foreach ($criteria as $criterion) {
            if (empty($criterion['is_mandatory'])) continue;
            $answer = $answers_by_criterion[(int) $criterion['id']] ?? null;
            $type = (string) ($criterion['type'] ?? '');
            if (!$answer || !$answer->isFilled($type)) return false;
            if ($type === 'file') {
                $link = $links[(int) $answer->data['file_link_id']] ?? null;
                if (!$link || empty($link['stored_file_id'])
                    || (int) $link['owner_company_id'] !== (int) $application->data['supplier_company_id']) return false;
                $extra = json_decode((string) ($link['extra'] ?? ''), true);
                if (($extra['purpose'] ?? '') === 'tender_application_upload'
                    && (int) ($extra['tender_id'] ?? 0) !== (int) $application->data['tender_id']) return false;
                if (!pb2bStorage::disk($link['storage_disk'])->exists($link['storage_path'])) return false;
            }
        }

        return true;
    }

    //переделать
    public function submit(int $tender_id, pb2bCompany $company, array $items, array $documents): pb2bTenderApplication
    {
        $model = new pb2bTenderModel();
        $model->query('START TRANSACTION');
        try {
            $model->lockForUpdate($tender_id);
            $tender = (new pb2bTenderService())->getTenderFromSupplier($tender_id, $company);
            $tender->assertApplicationOpen();
            $application = $tender->getApplicationBySupplier((int) $company->id) ?? $this->createDraft($tender, $company);
            if (!pb2bTenderApplicationPolicy::submit($application, $company)) throw new waException('Заявка не доступна', pb2bHttpStatus::FORBIDDEN);
            if (!$application->canEdit()) throw new waException('Заявку нельзя изменить в текущем статусе', pb2bHttpStatus::CONFLICT);
            if (!$this->canAccessProposal($application, $tender)) throw new waException('Заполните обязательные неценовые критерии', pb2bHttpStatus::CONFLICT);

            $approval = null;
            if ($tender->isApprovalRequired()) {
                $approval = (new pb2bDocflowRequestService())->getApprovedFromProvider((int) $company->id, (int) $tender->data['organizer_company_id']);
                if (!$approval) throw new waException('Необходимо одобрение покупателя', pb2bHttpStatus::CONFLICT);
            }

            $this->saveItems($application, $tender, $items);
            $this->assertPricesComplete($application, $tender);
            $this->saveDocuments($application, $tender, $documents);

            if ($application->canSubmit()) {
                $result = $application->applySubmit($approval?->id);
                if (!empty($result['error'])) throw new waException($result['message'] ?? 'Не удалось подать заявку', pb2bHttpStatus::CONFLICT);
            }
            $model->query('COMMIT');
            return $application;
        } catch (Throwable $e) {
            $model->query('ROLLBACK');
            throw $e;
        }
    }

    //переделать
    /**
     * @return array{tender: array, application: array, gates: array}
     * @throws waException
     */
    public function withdraw(int $tender_id, int $company_id): array
    {
        $tender_service = new pb2bTenderService();
        $company = $tender_service->getSupplierCompanyWithAssert($company_id);
        $tender = $tender_service->getTenderFromSupplier($tender_id, $company);
        $tender->assertApplicationOpen();

        $application = $tender->getApplicationBySupplier((int) $company->id);
        if (!$application) {
            throw new waException('Заявка не найдена', pb2bHttpStatus::NOT_FOUND);
        }
        if (!pb2bTenderApplicationPolicy::withdraw($application, $company)) {
            throw new waException('Заявка не доступна', pb2bHttpStatus::FORBIDDEN);
        }

        if (!$application->canWithdraw($tender)) {
            throw new waException('Заявку нельзя отозвать в текущем статусе', pb2bHttpStatus::CONFLICT);
        }
        $result = $application->applyWithdraw();
        if (!empty($result['error'])) {
            throw new waException(
                (string) ($result['message'] ?? 'Не удалось отозвать заявку'),
                pb2bHttpStatus::CONFLICT
            );
        }

        return $this->supplierApplicationPayload($tender, $application);
    }

    // Файлы заявки

    /**
     * @return array{file_link_id: int, filename: string, size: int, ext: string}
     * @throws waException
     */
    public function uploadFile(int $tender_id, int $company_id, waRequestFile $upload_file): array
    {
        $tender_service = new pb2bTenderService();
        $company = $tender_service->getSupplierCompanyWithAssert($company_id);
        $tender = $tender_service->getTenderFromSupplier($tender_id, $company);
        $tender->assertApplicationOpen();
        $application = $tender->getApplicationBySupplier((int) $company->id);
        if ($application && (!pb2bTenderApplicationPolicy::update($application, $company) || !$application->canEdit())) {
            throw new waException('Заявку нельзя изменить в текущем состоянии', pb2bHttpStatus::CONFLICT);
        }
        $upload = $this->fileStorageService->validateDocumentUpload($upload_file);
        $file_link = $this->fileStorageService->saveFileAndCreateLink(
            $upload_file,
            self::FILE_DIR_NAME,
            (int) $company->id,
            array('purpose' => 'tender_application_upload', 'tender_id' => (int) $tender->id)
        );

        return array(
            'file_link_id' => (int) $file_link->id,
            'filename' => (string) $file_link->data['filename'],
            'size' => $upload['size'],
            'ext' => $upload['ext'],
        );
    }

    public function downloadCriterionFileForSupplier(
        int $tender_id,
        int $application_id,
        int $criterion_id,
        int $company_id
    ): void {
        $company = (new pb2bTenderService())->getSupplierCompanyWithAssert($company_id);
        $application = $this->getApplicationWithAssert($application_id);
        if ((int) ($application->data['tender_id'] ?? 0) !== $tender_id
            || !pb2bTenderApplicationPolicy::view($application, $company)) {
            throw new waException('Файл критерия не найден', pb2bHttpStatus::NOT_FOUND);
        }
        $this->sendCriterionFile($application, $criterion_id);
    }

    public function downloadCriterionFileForBuyer(
        int $tender_id,
        int $application_id,
        int $criterion_id,
        int $company_id
    ): void {
        $company = (new pb2bTenderService())->getBuyerCompanyWithAssert($company_id);
        $application = $this->getApplicationWithAssert($application_id);
        if ((int) ($application->data['tender_id'] ?? 0) !== $tender_id
            || !pb2bTenderApplicationPolicy::viewAsBuyer($application, $company)) {
            throw new waException('Файл критерия не найден', pb2bHttpStatus::NOT_FOUND);
        }
        $this->sendCriterionFile($application, $criterion_id);
    }

    public function downloadDocumentFileForBuyer(
        int $tender_id,
        int $application_id,
        int $document_id,
        pb2bCompany $company
    ): void {
        $tender = (new pb2bTenderService())->getTenderWithAssert($tender_id);
        $application = $this->getApplicationWithAssert($application_id);
        if (!pb2bTenderPolicy::view($tender, $company)) {
            throw new waException('Тендер не доступен', pb2bHttpStatus::FORBIDDEN);
        }
        if ((int) $application->data['tender_id'] !== (int) $tender->id) {
            throw new waException('Документ заявки не найден', pb2bHttpStatus::NOT_FOUND);
        }
        foreach ($application->getDocuments() as $document) {
            if ((int) $document['id'] === $document_id) {
                $this->sendApplicationFile($application, (int) ($document['file_link_id'] ?? 0));
                return;
            }
        }
        throw new waException('Документ заявки не найден', pb2bHttpStatus::NOT_FOUND);
    }

    public function downloadDocumentFileForSupplier(
        int $tender_id,
        int $application_id,
        int $document_id,
        pb2bCompany $company
    ): void {
        $application = $this->getApplicationWithAssert($application_id);
        if ((int) $application->data['tender_id'] !== $tender_id
            || !pb2bTenderApplicationPolicy::view($application, $company)) {
            throw new waException('Документ заявки не найден', pb2bHttpStatus::NOT_FOUND);
        }

        $document = (new pb2bTenderApplicationDocumentModel())->getByField(array(
            'id' => $document_id,
            'application_id' => (int) $application->id,
        ));
        if (!$document || empty($document['file_link_id'])) {
            throw new waException('Документ заявки не найден', pb2bHttpStatus::NOT_FOUND);
        }
        $this->sendApplicationFile($application, (int) $document['file_link_id']);
    }

    private function sendCriterionFile(pb2bTenderApplication $application, int $criterion_id): void
    {
        $tender_id = (int) ($application->data['tender_id'] ?? 0);
        $criterion = null;
        foreach ((new pb2bTenderCriterionCollection())->getByTenderId($tender_id) as $row) {
            if ((int) ($row['id'] ?? 0) === $criterion_id) {
                $criterion = $row;
                break;
            }
        }
        if (!$criterion || (string) ($criterion['type'] ?? '') !== 'file') {
            throw new waException('Файл критерия не найден', pb2bHttpStatus::NOT_FOUND);
        }
        $file_link_id = 0;
        foreach ($application->getCriteria() as $answer) {
            if ((int) $answer->data['criterion_id'] === $criterion_id) {
                $file_link_id = (int) ($answer->data['file_link_id'] ?? 0);
                break;
            }
        }
        $this->sendApplicationFile($application, $file_link_id);
    }

    private function sendApplicationFile(pb2bTenderApplication $application, int $file_link_id): void
    {
        $file_link = new pb2bFileLink($file_link_id);
        $file = $file_link->id ? $file_link->getFile() : null;
        if (!$file || (int) ($file_link->data['owner_company_id'] ?? 0)
            !== (int) ($application->data['supplier_company_id'] ?? 0)) {
            throw new waException('Файл заявки не найден', pb2bHttpStatus::NOT_FOUND);
        }
        $path = pb2bStorage::disk($file->data['storage_disk'])->path($file->data['storage_path']);
        if (!is_file($path)) {
            throw new waException('Файл заявки не найден', pb2bHttpStatus::NOT_FOUND);
        }
        waFiles::readFile($path, $file_link->data['filename']);
    }

    // Рассмотрение заявок покупателем

    /**
     * @return array{tender: array, applications: list<array>}
     * @throws waException
     */
    public function getForBuyer(int $tender_id, int $company_id): array
    {
        $tender_service = new pb2bTenderService($this->statusService);
        $company = $tender_service->getBuyerCompanyWithAssert($company_id);
        $tender = $tender_service->getTenderFromBuyer($tender_id, $company);

        $include_prices = pb2bTenderStatus::isBuyerPriceVisible((pb2bTenderStatus::tryFromId((int) $tender->data['status'])?->value ?? ''));
        $collection = new pb2bTenderApplicationCollection('tender_id=' . (int) $tender->id);
        $rows = $collection->getCollection(array('includes' => array('counts', 'supplier')));
        $applications = array();
        foreach ($rows as $row) {
            $application = new pb2bTenderApplication((int) $row['id']);
            $application_prices_visible = $include_prices
                && $application->isSubmitted();
            $applications[] = $this->serializeApplication($application, $application_prices_visible, false, true, $row);
        }

        $counts_by_tender = (new pb2bTenderApplicationCollection())->applicationCountsByTenderIds(array((int) $tender->id));
        $counts = $counts_by_tender[(int) $tender->id];
        $tender_payload = pb2bTenderResource::make($tender)->additional($counts)->resolve();
        $tender_payload['participants_count'] = array_sum($counts);
        $tender_payload['proposals_count'] = $counts[pb2bTenderApplication::STATUS_SUBMITTED];
        return array(
            'tender' => $tender_payload,
            'applications' => $applications,
            'prices_visible' => $include_prices ? 1 : 0,
        );
    }


    public function getApplicationForTender(int $application_id, pb2bTender $tender): pb2bTenderApplication
    {
        $application = $this->getApplicationWithAssert($application_id);
        if ((int) $application->data['tender_id'] !== (int) $tender->id) {
            throw new waException('Заявка не найдена', pb2bHttpStatus::NOT_FOUND);
        }

        return $application;
    }

    /**
     * Решения организатора по гейтам заявки (approval / qualification / admission).
     * Статус тендера не меняет. Идемпотентность: повтор того же кода при уже выставленном — 200.
     *
     * @param array{
     *   approval_status?: string|null,
     *   qualification_status?: string|null,
     *   admission_status?: string|null,
     *   comment?: string|null,
     *   approval_comment?: string|null,
     *   qualification_comment?: string|null,
     *   admission_comment?: string|null
     * } $payload
     * @return array{tender: array, application: array, prices_visible: int}
     * @throws waException
     */
    public function decideForBuyer(int $tender_id, int $company_id, int $application_id, array $payload): array
    {
        $tender_service = new pb2bTenderService();
        $company = $tender_service->getBuyerCompanyWithAssert($company_id);
        $tender = $tender_service->getTenderFromBuyer($tender_id, $company);

        $application = $this->getApplicationForTender($application_id, $tender);
        $row = $application->data;
        $approval_status = $this->optionalDecisionCode($payload, 'approval_status');
        $qualification_status = $this->optionalDecisionCode($payload, 'qualification_status');
        $admission_status = $this->optionalDecisionCode($payload, 'admission_status');
        if ($approval_status === null && $qualification_status === null && $admission_status === null) {
            throw new waException(
                'Укажите хотя бы одно решение: approval_status, qualification_status или admission_status',
                pb2bHttpStatus::BAD_REQUEST
            );
        }

        $status = $application->getStatusCode();
        $has_preliminary_decision = $approval_status !== null || $qualification_status !== null;
        if ($has_preliminary_decision && $admission_status !== null) {
            throw new waException(
                'Предварительные решения и допуск заявки выполняются отдельно',
                pb2bHttpStatus::BAD_REQUEST
            );
        }
        if ($has_preliminary_decision) {
            $tender->assertApplicationOpen();
            if ($status !== pb2bTenderApplication::STATUS_DRAFT) {
                throw new waException(
                    'Одобрение и квалификация выполняются до подачи предложения',
                    pb2bHttpStatus::CONFLICT
                );
            }
            if (!$this->mandatoryCriteriaAnswered($application, $tender->getCriteria(), $application->getCriteria())) {
                throw new waException(
                    'Сначала поставщик должен заполнить обязательные неценовые критерии',
                    pb2bHttpStatus::CONFLICT
                );
            }
        }
        if ($admission_status !== null && !$application->isSubmitted()) {
            throw new waException(
                'Допуск можно выполнить только по поданному предложению',
                pb2bHttpStatus::CONFLICT
            );
        }

        $shared_comment = trim((string) ($payload['comment'] ?? ''));
        $data = $row;
        $touched = false;

        if ($approval_status !== null) {
            $touched = $this->applyApprovalDecision(
                $data,
                $tender,
                $approval_status,
                $shared_comment,
                isset($payload['approval_comment']) ? trim((string) $payload['approval_comment']) : null
            ) || $touched;
        }
        if ($qualification_status !== null) {
            $touched = $this->applyQualificationDecision(
                $data,
                $qualification_status,
                $shared_comment,
                isset($payload['qualification_comment']) ? trim((string) $payload['qualification_comment']) : null
            ) || $touched;
        }
        if ($admission_status !== null) {
            $touched = $this->applyAdmissionDecision(
                $data,
                $admission_status,
                $shared_comment,
                isset($payload['admission_comment']) ? trim((string) $payload['admission_comment']) : null
            ) || $touched;
        }

        if ($touched) {
            $result = $admission_status !== null
                ? (new pb2bTenderApplicationStatusService())->transition($application, $admission_status, $data)
                : $application->save($data);
            if (!empty($result['error'])) {
                throw new waException(
                    (string) ($result['message'] ?? 'Не удалось сохранить решение'),
                    pb2bHttpStatus::BAD_REQUEST
                );
            }
        }

        $prices_visible = pb2bTenderStatus::isBuyerPriceVisible(pb2bTenderStatus::tryFromId((int) $tender->data['status'])?->value ?? '');
        return array(
            'tender' => pb2bTenderResource::make($tender)->resolve(),
            'application' => $this->serializeApplication(
                $application,
                $prices_visible && $application->isSubmitted(),
                true,
                true
            ),
            'prices_visible' => (int) $prices_visible,
        );
    }

    // Ранжирование и выбор победителя

    /**
     * Сравнение КП для организатора после вскрытия (на лету, без persist ранга).
     *
     * @return array{
     *   tender_id:int,
     *   status:string,
     *   itemized_enabled:int,
     *   currency:string,
     *   applications:list<array<string,mixed>>
     * }
     * @throws waException
     */
    public function rankingForBuyer(int $tender_id, int $company_id): array
    {
        $tender_service = new pb2bTenderService();
        $company = $tender_service->getBuyerCompanyWithAssert($company_id);
        $tender = $tender_service->getTenderFromBuyer($tender_id, $company);

        $status_code = (pb2bTenderStatus::tryFromId((int) $tender->data['status'])?->value ?? '');
        if (!pb2bTenderStatus::isBuyerPriceVisible($status_code)) {
            throw new waException(
                'Сначала начните рассмотрение заявок',
                pb2bHttpStatus::CONFLICT
            );
        }

        $tender_row = $tender->data;
        $itemized = !empty($tender_row['itemized_enabled']) ? 1 : 0;
        $currency = trim((string) ($tender_row['currency'] ?? 'RUB'));
        if ($currency === '') {
            $currency = 'RUB';
        }

        $notice_items = array();
        foreach ($tender->getItems() as $item) {
            if (!is_array($item)) {
                continue;
            }
            $tid = (int) ($item['id'] ?? 0);
            if ($tid <= 0) {
                continue;
            }
            $notice_items[$tid] = array(
                'tender_item_id' => $tid,
                'name' => (string) ($item['name'] ?? ''),
                'qty' => $item['qty'] ?? null,
                'unit' => $item['unit'] ?? null,
                'vat_rate' => $item['vat_rate'] ?? null,
                'sort' => (int) ($item['sort'] ?? 0),
            );
        }

        $candidates = array();
        foreach ($this->eligibleApplicationsForBuyer($tender) as $eligible) {
            $built = $this->buildRankingCandidate(
                $eligible['application'],
                $eligible['row'],
                $notice_items,
                $eligible['admission_status']
            );
            if ($built === null) {
                continue;
            }
            $candidates[] = $built;
        }

        $documents = array();
        $criteria = array();
        $application_ids = array_column($candidates, 'application_id');
        foreach ((new pb2bTenderApplicationDocumentCollection())->getByApplicationIds($application_ids) as $document) {
            $documents[(int) $document['application_id']][] = $document;
        }
        foreach ((new pb2bTenderApplicationCriterionCollection())->getByApplicationIds($application_ids) as $answer) {
            $criteria[(int) $answer['application_id']][] = $answer;
        }
        foreach ($candidates as &$candidate) {
            $id = (int) $candidate['application_id'];
            $candidate['comparison'] = array(
                'items' => $candidate['items'],
                'totals' => $this->comparisonTotals($candidate['items']),
                'documents' => pb2bTenderApplicationDocumentResource::collection($documents[$id] ?? array()),
                'criteria' => pb2bTenderApplicationCriterionResource::collection($criteria[$id] ?? array()),
            );
        }
        unset($candidate);

        usort($candidates, fn(array $a, array $b): int =>
            ($a['total'] <=> $b['total']) ?: $this->compareRankingTieBreak($a, $b)
        );
        $this->assignCompetitionRanks($candidates, 'total', 'rank');

        if ($itemized) {
            $this->assignItemizedRanks($candidates, $notice_items);
        } else {
            foreach ($candidates as &$candidate) {
                unset($candidate['items']);
            }
            unset($candidate);
        }

        return array(
            'tender_id' => (int) $tender->id,
            'status' => $status_code,
            'itemized_enabled' => $itemized,
            'currency' => $currency,
            'applications' => $candidates,
            'comparison' => array(
                'items' => array_values($notice_items),
                'documents' => pb2bTenderDocumentResource::collection($tender->getDocuments(pb2bTenderDocument::KIND_REQUIREMENT)),
                'criteria' => pb2bTenderCriterionResource::collection($tender->getCriteria()),
            ),
        );
    }

    /**
     * Состояние черновика выбора победителя для организатора.
     *
     * @return array<string, mixed>
     * @throws waException
     */
    public function getWinnerStateForBuyer(int $tender_id, int $company_id): array
    {
        $tender_service = new pb2bTenderService();
        $company = $tender_service->getBuyerCompanyWithAssert($company_id);
        $tender = $tender_service->getTenderFromBuyer($tender_id, $company);
        $this->assertWinnerReviewStarted($tender);

        return $this->buildWinnerState($tender, $company);
    }

    /**
     * Режим all: один победитель на всю процедуру.
     *
     * @return array<string, mixed>
     * @throws waException
     */
    public function selectWinnerAll(int $tender_id, int $company_id, int $application_id): array
    {
        $tender_service = new pb2bTenderService();
        $company = $tender_service->getBuyerCompanyWithAssert($company_id);
        $tender = $tender_service->getTenderWithAssert($tender_id);
        if (!pb2bTenderPolicy::selectWinner($tender, $company)) {
            throw new waException('Тендер не доступен', pb2bHttpStatus::FORBIDDEN);
        }
        $this->assertWinnerPriceRequest($tender);
        $this->assertWinnerDraftEditable($tender);

        if ($application_id <= 0) {
            throw new waException('Не указана заявка', pb2bHttpStatus::BAD_REQUEST);
        }
        $application = $this->getApplicationWithAssert($application_id);
        if (!$this->isEligibleForWinnerSelection($application, (int) $tender->id)) {
            throw new waException('Заявка не участвует в выборе победителя', pb2bHttpStatus::CONFLICT);
        }

        $mode_id = pb2bTender::winnerSelectionModeCodeToId('all');
        if ($mode_id <= 0) {
            throw new waException('Режим выбора победителя не настроен', pb2bHttpStatus::BAD_REQUEST);
        }

        $model = new pb2bTenderApplicationModel();
        $model->query('START TRANSACTION');
        try {
            $this->clearAllWinnerFlags($tender);
            $row = $application->data;
            unset($row['create_datetime'], $row['update_datetime']);
            $row['is_winner'] = 1;
            $row['_winner_via_service'] = 1;
            $saved = $application->save($row);
            if (!empty($saved['error'])) {
                throw new waException(
                    (string) ($saved['message'] ?? 'Не удалось сохранить победителя'),
                    pb2bHttpStatus::BAD_REQUEST
                );
            }

            $this->saveTenderWinnerDraftFields($tender, array(
                'winner_selection_mode' => $mode_id,
                'finished_without_winner' => 0,
                'finished_without_winner_reason' => null,
            ));

            $state = $this->buildWinnerState($tender, $company);
            $model->query('COMMIT');

            return $state;
        } catch (Throwable $e) {
            $model->query('ROLLBACK');
            throw $e;
        }
    }

    /**
     * Режим positional: победитель по позициям (только itemized).
     *
     * @param list<array{tender_item_id?: mixed, application_id?: mixed}> $items
     * @return array<string, mixed>
     * @throws waException
     */
    public function selectWinnerPositional(int $tender_id, int $company_id, array $items): array
    {
        $tender_service = new pb2bTenderService();
        $company = $tender_service->getBuyerCompanyWithAssert($company_id);
        $tender = $tender_service->getTenderWithAssert($tender_id);
        if (!pb2bTenderPolicy::selectWinner($tender, $company)) {
            throw new waException('Тендер не доступен', pb2bHttpStatus::FORBIDDEN);
        }
        $this->assertWinnerPriceRequest($tender);
        $this->assertWinnerDraftEditable($tender);
        $tender_row = $tender->data;
        if (empty($tender_row['itemized_enabled'])) {
            throw new waException(
                'Попозиционный выбор доступен только при включённой попозиционной закупке',
                pb2bHttpStatus::CONFLICT
            );
        }

        $notice_ids = array();
        $notice_names = array();
        foreach ($tender->getItems() as $item) {
            if (!is_array($item)) {
                continue;
            }
            $tid = (int) ($item['id'] ?? 0);
            if ($tid <= 0) {
                continue;
            }
            $notice_ids[$tid] = true;
            $notice_names[$tid] = (string) ($item['name'] ?? '');
        }
        if ($notice_ids === array()) {
            throw new waException('У тендера нет позиций для выбора', pb2bHttpStatus::CONFLICT);
        }

        $map = array();
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $tid = (int) ($row['tender_item_id'] ?? 0);
            $aid = (int) ($row['application_id'] ?? 0);
            if ($tid <= 0 || $aid <= 0) {
                throw new waException('Укажите tender_item_id и application_id', pb2bHttpStatus::BAD_REQUEST);
            }
            if (!isset($notice_ids[$tid])) {
                throw new waException('Позиция извещения не найдена', pb2bHttpStatus::BAD_REQUEST);
            }
            if (isset($map[$tid])) {
                throw new waException('Дубликат позиции в выборе победителя', pb2bHttpStatus::BAD_REQUEST);
            }
            $map[$tid] = $aid;
        }

        $eligible_by_id = array();
        foreach ($this->eligibleApplicationsForBuyer($tender) as $eligible) {
            $aid = (int) $eligible['application']->id;
            $eligible_by_id[$aid] = $eligible['application'];
        }

        $application_items = array();
        foreach ($map as $tid => $aid) {
            if (!isset($eligible_by_id[$aid])) {
                throw new waException(
                    'Заявка не участвует в выборе победителя',
                    pb2bHttpStatus::CONFLICT
                );
            }
            if (!isset($application_items[$aid])) {
                $application_items[$aid] = array_column($eligible_by_id[$aid]->getItems(), null, 'tender_item_id');
            }
            if (!isset($application_items[$aid][$tid])) {
                throw new waException(
                    'У заявки нет цены по позиции «' . ($notice_names[$tid] !== '' ? $notice_names[$tid] : $tid) . '»',
                    pb2bHttpStatus::CONFLICT
                );
            }
        }

        $mode_id = pb2bTender::winnerSelectionModeCodeToId('positional');
        if ($mode_id <= 0) {
            throw new waException('Режим выбора победителя не настроен', pb2bHttpStatus::BAD_REQUEST);
        }

        $model = new pb2bTenderApplicationModel();
        $model->query('START TRANSACTION');
        try {
            $this->clearAllWinnerFlags($tender);

            foreach ($map as $tid => $aid) {
                $item_row = $application_items[$aid][$tid];
                $item_id = (int) ($item_row['id'] ?? 0);
                $object = new pb2bTenderApplicationItem($item_id > 0 ? $item_id : null);
                $save_row = $item_row;
                unset($save_row['create_datetime'], $save_row['update_datetime']);
                $save_row['is_winner'] = 1;
                $save_row['_winner_via_service'] = 1;
                $saved = $object->save($save_row);
                if (!empty($saved['error'])) {
                    throw new waException(
                        (string) ($saved['message'] ?? 'Не удалось сохранить победителя позиции'),
                        pb2bHttpStatus::BAD_REQUEST
                    );
                }
            }

            $this->saveTenderWinnerDraftFields($tender, array(
                'winner_selection_mode' => $mode_id,
                'finished_without_winner' => 0,
                'finished_without_winner_reason' => null,
            ));

            $state = $this->buildWinnerState($tender, $company);
            $model->query('COMMIT');

            return $state;
        } catch (Throwable $e) {
            $model->query('ROLLBACK');
            throw $e;
        }
    }

    /**
     * Сброс черновика выбора победителя.
     *
     * @return array<string, mixed>
     * @throws waException
     */
    public function clearWinnerDraft(int $tender_id, int $company_id): array
    {
        $tender_service = new pb2bTenderService();
        $company = $tender_service->getBuyerCompanyWithAssert($company_id);
        $tender = $tender_service->getTenderWithAssert($tender_id);
        if (!pb2bTenderPolicy::selectWinner($tender, $company)) {
            throw new waException('Тендер не доступен', pb2bHttpStatus::FORBIDDEN);
        }
        $this->assertWinnerPriceRequest($tender);
        $this->assertWinnerDraftEditable($tender);

        $mode_id = pb2bTender::winnerSelectionModeCodeToId('none');
        if ($mode_id <= 0) {
            $mode_id = 1;
        }

        $model = new pb2bTenderApplicationModel();
        $model->query('START TRANSACTION');
        try {
            $this->clearAllWinnerFlags($tender);
            $this->saveTenderWinnerDraftFields($tender, array(
                'winner_selection_mode' => $mode_id,
                'finished_without_winner' => 0,
                'finished_without_winner_reason' => null,
            ));

            $state = $this->buildWinnerState($tender, $company);
            $model->query('COMMIT');

            return $state;
        } catch (Throwable $e) {
            $model->query('ROLLBACK');
            throw $e;
        }
    }

    /**
     * Перед finish-without: сброс awards + mode=none + finished_without + reason.
     * Статус тендера не меняет (это TenderService).
     *
     * @throws waException
     */
    public function applyFinishWithoutWinnerDraft(int $tender_id, int $company_id, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new waException(
                'Укажите причину завершения без победителя',
                pb2bHttpStatus::BAD_REQUEST
            );
        }
        $tender_service = new pb2bTenderService();
        $company = $tender_service->getBuyerCompanyWithAssert($company_id);
        $tender = $tender_service->getTenderWithAssert($tender_id);
        if (!pb2bTenderPolicy::selectWinner($tender, $company)) {
            throw new waException('Тендер не доступен', pb2bHttpStatus::FORBIDDEN);
        }
        $this->assertWinnerPriceRequest($tender);
        $this->assertWinnerDraftEditable($tender);

        $mode_id = pb2bTender::winnerSelectionModeCodeToId('none');
        if ($mode_id <= 0) {
            $mode_id = 1;
        }

        $this->clearAllWinnerFlags($tender);
        $this->saveTenderWinnerDraftFields($tender, array(
            'winner_selection_mode' => $mode_id,
            'finished_without_winner' => 1,
            'finished_without_winner_reason' => $reason,
        ));
    }

    /**
     * Зафиксировать completed после подведения итогов.
     *
     * @throws waException
     */
    public function markWinnerSelectionCompleted(
        int $tender_id,
        int $company_id,
        bool $finished_without_winner
    ): void {
        $tender_service = new pb2bTenderService();
        $company = $tender_service->getBuyerCompanyWithAssert($company_id);
        $tender = $tender_service->getTenderWithAssert($tender_id);
        if (!pb2bTenderPolicy::completeWinner($tender, $company)) {
            throw new waException('Тендер не доступен', pb2bHttpStatus::FORBIDDEN);
        }
        $data = $tender->data;
        $data['winner_selection_completed'] = 1;
        if (!$finished_without_winner) {
            $data['finished_without_winner'] = 0;
            $data['finished_without_winner_reason'] = null;
        } else {
            $data['finished_without_winner'] = 1;
        }
        $this->saveTenderWinnerDraftFields($tender, array(
            'winner_selection_completed' => (int) $data['winner_selection_completed'],
            'finished_without_winner' => (int) $data['finished_without_winner'],
            'finished_without_winner_reason' => $data['finished_without_winner_reason'],
        ));
    }









    // Общие загрузчики и проверки

   

    // Решения по заявке

    /**
     * @param array<string, mixed> $payload
     */
    private function optionalDecisionCode(array $payload, string $key): ?string
    {
        if (!array_key_exists($key, $payload) || $payload[$key] === null || $payload[$key] === '') {
            return null;
        }

        return trim((string) $payload[$key]);
    }

    /**
     * @param array<string, mixed> $data
     * @return bool true если нужно сохранить (статус реально меняется)
     * @throws waException
     */
    private function applyApprovalDecision(
        array &$data,
        pb2bTender $tender,
        string $new_code,
        string $shared_comment,
        ?string $specific_comment
    ): bool {
        $approval_required = !empty($tender->data['approval_required']);
        $current = trim((string) ($data['approval_status'] ?? ''));
        if (!$approval_required || $current === 'not_required') {
            throw new waException(
                'Одобрение не требуется для этого тендера',
                pb2bHttpStatus::CONFLICT
            );
        }
        if ($current === $new_code) {
            return false;
        }
        if ($current !== 'pending') {
            throw new waException('По одобрению решение уже принято', pb2bHttpStatus::CONFLICT);
        }
        if (!in_array($new_code, array('approved', 'rejected'), true)) {
            throw new waException('Недопустимый статус одобрения', pb2bHttpStatus::BAD_REQUEST);
        }
        $comment = ($specific_comment !== null && $specific_comment !== '' ? $specific_comment : $shared_comment);
        if ($new_code === 'rejected' && $comment === '') {
            throw new waException('Укажите причину отклонения одобрения', pb2bHttpStatus::CONFLICT);
        }
        $data['approval_status'] = $new_code;
        if ($comment !== '') {
            $data['approval_comment'] = $comment;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $data
     * @throws waException
     */
    private function applyQualificationDecision(
        array &$data,
        string $new_code,
        string $shared_comment,
        ?string $specific_comment
    ): bool {
        $current = trim((string) ($data['qualification_status'] ?? ''));
        if ($current === 'not_required' || $current === '') {
            throw new waException(
                'Квалификация не требуется для этой заявки',
                pb2bHttpStatus::CONFLICT
            );
        }
        if ($current === $new_code) {
            return false;
        }
        if ($current !== 'pending') {
            throw new waException('По квалификации решение уже принято', pb2bHttpStatus::CONFLICT);
        }
        if (!in_array($new_code, array('passed', 'failed'), true)) {
            throw new waException('Недопустимый статус квалификации', pb2bHttpStatus::BAD_REQUEST);
        }
        $comment = ($specific_comment !== null && $specific_comment !== '' ? $specific_comment : $shared_comment);
        if ($new_code === 'failed' && $comment === '') {
            throw new waException('Укажите причину отказа в квалификации', pb2bHttpStatus::CONFLICT);
        }
        $data['qualification_status'] = $new_code;
        if ($comment !== '') {
            $data['qualification_comment'] = $comment;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $data
     * @throws waException
     */
    private function applyAdmissionDecision(
        array &$data,
        string $new_code,
        string $shared_comment,
        ?string $specific_comment
    ): bool {
        $current = trim((string) ($data['admission_status'] ?? ''));
        if ($current === $new_code) {
            return false;
        }
        if ($current !== 'pending') {
            throw new waException('По допуску решение уже принято', pb2bHttpStatus::CONFLICT);
        }
        if (!in_array($new_code, array('admitted', 'rejected'), true)) {
            throw new waException('Недопустимый статус допуска', pb2bHttpStatus::BAD_REQUEST);
        }
        $comment = ($specific_comment !== null && $specific_comment !== '' ? $specific_comment : $shared_comment);
        if ($new_code === 'rejected' && $comment === '') {
            throw new waException('Укажите причину отказа в допуске', pb2bHttpStatus::CONFLICT);
        }
        $data['admission_status'] = $new_code;
        if ($comment !== '') {
            $data['admission_comment'] = $comment;
        }

        return true;
    }

    // Подготовка данных заявки

    /**
     * @return array{tender: array, application: array, gates: array}
     */
    private function supplierApplicationPayload(pb2bTender $tender, pb2bTenderApplication $application): array
    {
        return array(
            'tender' => pb2bTenderResource::make($tender)->forSupplier()->resolve(),
            'application' => $this->serializeApplication($application, true),
            'gates' => $this->gatePayload($application, $tender),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeApplication(
        pb2bTenderApplication $application,
        bool $include_prices,
        bool $detail = true,
        bool $include_winner = false,
        ?array $summary = null
    ): array {
        $resource = pb2bTenderApplicationResource::make($application)
            ->withPrices($include_prices)
            ->withWinnerFlags($include_winner);
        if ($detail) {
            $items = $application->getItems();
            $documents = $application->getDocuments();
            $resource->withItems($items)->withDocuments($documents)->withCriteria($application->getCriteria());
            $items_count = count($items);
            $documents_count = count(array_filter($documents, static fn(array $row): bool => (int) ($row['file_link_id'] ?? 0) > 0));
        } else {
            $items_count = (int) ($summary['items_count'] ?? 0);
            $documents_count = (int) ($summary['documents_count'] ?? 0);
        }
        $payload = $resource->resolve();
        $payload['has_documents'] = $documents_count > 0 ? 1 : 0;
        $payload['documents_count'] = $documents_count;
        $payload['items_count'] = $items_count;
        $payload['supplier'] = $this->serializeSupplierCompany((int) $payload['supplier_company_id'], $summary);
        if (!$detail) {
            unset($payload['items'], $payload['documents'], $payload['criteria']);
        }

        return $payload;
    }

    /**
     * @return array{id: int, name: string, fullname: string, inn: string, address: string, phone: string}|null
     */
    private function serializeSupplierCompany(int $company_id, ?array $summary = null): ?array
    {
        if ($summary !== null) {
            $row = $summary['supplier'];
            if (!$row) {
                return null;
            }
            $company = new pb2bCompany();
            foreach ($row as $field => $value) {
                $company->setField($field, $value);
            }
        } else {
            $company = new pb2bCompany($company_id);
            if (!$company->id) {
                return null;
            }
            $row = $company->data;
        }

        return array(
            'id' => (int) $row['id'],
            'name' => (string) ($row['name'] ?? ''),
            'fullname' => trim($company->getFullName()),
            'inn' => (string) ($row['inn'] ?? ''),
            'address' => trim((string) ($row['jur_address'] ?? '')),
            'phone' => trim((string) ($row['phone'] ?? '')),
        );
    }

    // Сохранение позиций и документов

    /**
     * @param list<array<string, mixed>> $rows
     */
    private function saveItems(pb2bTenderApplication $application, pb2bTender $tender, array $rows): void
    {
        $notice = array_column($tender->getItems(), null, 'id');
        $remaining = array_column($application->getItems(), null, 'tender_item_id');
        $seen = array();
        foreach ($rows as $sort => $row) {
            if (!is_array($row)) {
                throw new waException('Некорректная позиция заявки', pb2bHttpStatus::BAD_REQUEST);
            }
            $tender_item_id = (int) ($row['tender_item_id'] ?? $row['id'] ?? 0);
            if (!isset($notice[$tender_item_id]) || isset($seen[$tender_item_id])) {
                throw new waException('Неизвестная или повторная позиция извещения', pb2bHttpStatus::BAD_REQUEST);
            }
            $vat_rate = $row['vat_rate'] ?? null;
            if (!in_array($vat_rate, array('0%', '10%', '20%', 'Без НДС'), true)
                && (!is_string($vat_rate) || $vat_rate !== ($remaining[$tender_item_id]['vat_rate'] ?? null)))
                throw new waException('Выберите ставку НДС для каждой позиции', pb2bHttpStatus::BAD_REQUEST);
            if (!is_scalar($row['price_per_unit'] ?? null) || !preg_match('/^[0-9]{1,16}(?:[.][0-9]{1,2})?$/D', (string) $row['price_per_unit']))
                throw new waException('Укажите цену за единицу с точностью до копеек', pb2bHttpStatus::BAD_REQUEST);
            $seen[$tender_item_id] = true;
            $item = new pb2bTenderApplicationItem(isset($remaining[$tender_item_id]) ? (int) $remaining[$tender_item_id]['id'] : null);
            $save = $item->save(array(
                'application_id' => (int) $application->id,
                'tender_item_id' => $tender_item_id,
                'name' => $remaining[$tender_item_id]['name'] ?? $notice[$tender_item_id]['name'],
                'qty' => $notice[$tender_item_id]['qty'] ?? null,
                'unit' => $notice[$tender_item_id]['unit'] ?? null,
                'price_per_unit' => $row['price_per_unit'] ?? null,
                'vat_rate' => $vat_rate,
                'comment' => $row['comment'] ?? null,
                'sort' => (int) ($row['sort'] ?? $sort),
            ));
            if (!empty($save['error'])) {
                throw new waException((string) ($save['message'] ?? 'Не удалось сохранить цену'), pb2bHttpStatus::BAD_REQUEST);
            }
            unset($remaining[$tender_item_id]);
        }
        foreach ($remaining as $row) {
            $result = (new pb2bTenderApplicationItem((int) $row['id']))->delete();
            if (!empty($result['error'])) {
                throw new waException((string) ($result['message'] ?? 'Не удалось удалить цену'), pb2bHttpStatus::BAD_REQUEST);
            }
        }
    }







    /**
     * @param list<array<string, mixed>> $rows
     */
    private function saveDocuments(pb2bTenderApplication $application, pb2bTender $tender, array $rows): void
    {
        foreach ($rows as $row) {
            if (!is_array($row)) {
                throw new waException('Некорректные данные заявки', pb2bHttpStatus::BAD_REQUEST);
            }
        }
        $requirements = array_column($tender->getDocuments(pb2bTenderDocument::KIND_REQUIREMENT), null, 'id');
        $remaining = array_column($application->getDocuments(), null, 'tender_document_id');
        $this->assertApplicationFileLinks($application, array_column($rows, 'file_link_id'));
        $this->assertApplicationFileLinks($application, array_map(static fn(pb2bTenderApplicationCriterion $answer) => $answer->data['file_link_id'] ?? null, $application->getCriteria()));
        $seen = array();
        foreach ($rows as $sort => $row) {
            $requirement_id = (int) ($row['tender_document_id'] ?? 0);
            if (!isset($requirements[$requirement_id]) || isset($seen[$requirement_id]))
                throw new waException('Неизвестное или повторное требование к документу', pb2bHttpStatus::BAD_REQUEST);
            if ((int) ($row['file_link_id'] ?? 0) <= 0) throw new waException('Укажите файл документа', pb2bHttpStatus::BAD_REQUEST);
            $seen[$requirement_id] = true;
            $object = new pb2bTenderApplicationDocument(isset($remaining[$requirement_id]) ? (int) $remaining[$requirement_id]['id'] : null);
            $save = $object->save(array(
                'application_id' => (int) $application->id,
                'tender_document_id' => $requirement_id,
                'name' => $requirements[$requirement_id]['name'],
                'comment' => $row['comment'] ?? null,
                'file_link_id' => $row['file_link_id'] ?? null,
                'sort' => (int) $sort,
            ));
            if (!empty($save['error'])) {
                throw new waException((string) ($save['message'] ?? 'Не удалось сохранить документ заявки'), pb2bHttpStatus::BAD_REQUEST);
            }
            unset($remaining[$requirement_id]);
        }
        foreach ($requirements as $id => $requirement) {
            if (!empty($requirement['is_required']) && !isset($seen[$id]))
                throw new waException('Загрузите обязательные документы', pb2bHttpStatus::CONFLICT);
        }
        foreach ($remaining as $row) {
            $result = (new pb2bTenderApplicationDocument((int) $row['id']))->delete();
            if (!empty($result['error'])) {
                throw new waException((string) ($result['message'] ?? 'Не удалось удалить документ заявки'), pb2bHttpStatus::BAD_REQUEST);
            }
        }
    }

    private function assertApplicationFileLinks(pb2bTenderApplication $application, array $file_link_ids): void
    {
        foreach ($file_link_ids as $id) {
            if ($id !== null && $id !== '' && (!is_int($id) && !is_string($id) || !ctype_digit((string) $id))) {
                throw new waException('Некорректный идентификатор вложения', pb2bHttpStatus::BAD_REQUEST);
            }
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $file_link_ids))));
        if (!$ids) {
            return;
        }
        $links = (new pb2bFileLinkCollection())->getByIds($ids);
        $attached = null;
        foreach ($ids as $id) {
            $link = $links[$id] ?? null;
            if (!$link || empty($link['stored_file_id'])) {
                throw new waException('Вложение не найдено. Загрузите файл повторно', pb2bHttpStatus::NOT_FOUND);
            }
            if ((int) $link['owner_company_id'] !== (int) $application->data['supplier_company_id']) {
                throw new waException('Файл не принадлежит поставщику', pb2bHttpStatus::FORBIDDEN);
            }
            $extra = json_decode((string) ($link['extra'] ?? ''), true);
            if (($extra['purpose'] ?? '') === 'tender_application_upload') {
                if ((int) ($extra['tender_id'] ?? 0) !== (int) $application->data['tender_id']) {
                    throw new waException('Файл загружен для другого тендера', pb2bHttpStatus::FORBIDDEN);
                }
            } else {
                if ($attached === null) {
                    $attached = array_fill_keys(array_merge(
                        array_column($application->getDocuments(), 'file_link_id'),
                        array_map(static fn(pb2bTenderApplicationCriterion $answer) => $answer->data['file_link_id'] ?? null, $application->getCriteria())
                    ), true);
                }
                if (!isset($attached[$id])) {
                    throw new waException('Файл не связан с заявкой. Загрузите его повторно', pb2bHttpStatus::FORBIDDEN);
                }
            }
            if (!pb2bStorage::disk($link['storage_disk'])->exists($link['storage_path'])) {
                throw new waException('Файл отсутствует в хранилище. Загрузите его повторно', pb2bHttpStatus::NOT_FOUND);
            }
        }
    }

    private function assertPricesComplete(pb2bTenderApplication $application, pb2bTender $tender): void
    {
        $prices = array();
        $rows = $application->getItems();
        foreach (is_array($rows) ? $rows : array() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $prices[(int) ($row['tender_item_id'] ?? 0)] = (float) ($row['price_per_unit'] ?? 0);
        }
        foreach ($tender->getItems() as $item) {
            if (!is_array($item)) {
                continue;
            }
            $item_id = (int) ($item['id'] ?? 0);
            if ($item_id <= 0) {
                continue;
            }
            if (($prices[$item_id] ?? 0) <= 0) {
                throw new waException('Укажите цену по каждой позиции извещения', pb2bHttpStatus::CONFLICT);
            }
        }
    }

    // Выборка тендеров и расчёт рейтинга

    private function comparisonTotals(array $items): array
    {
        $with_vat = 0.0;
        $without_vat = 0.0;
        $rates = array();
        $known = (bool) $items;
        foreach ($items as $item) {
            $amount = (float) $item['line_total'];
            $with_vat += $amount;
            $raw = trim((string) ($item['vat_rate'] ?? ''));
            if (in_array($raw, array('none', 'without', 'Без НДС'), true)) {
                $rate = 0.0;
                $label = 'Без НДС';
            } elseif (preg_match('/^(\d+(?:[.,]\d+)?)\s*%?$/u', $raw, $matches)) {
                $rate = (float) str_replace(',', '.', $matches[1]);
                $label = (string) $rate . '%';
            } else {
                $known = false;
                continue;
            }
            $rates[$label] = $label;
            $without_vat += $amount / (1 + $rate / 100);
        }

        return array(
            'with_vat' => round($with_vat, 2),
            'without_vat' => $known ? round($without_vat, 2) : null,
            'vat' => $known ? round($with_vat - $without_vat, 2) : null,
            'vat_rates' => $known ? array_values($rates) : array(),
        );
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, array<string, mixed>> $notice_items
     * @return array<string, mixed>|null
     */
    private function buildRankingCandidate(
        pb2bTenderApplication $application,
        array $row,
        array $notice_items,
        string $admission
    ): ?array {
        $application_id = (int) $application->id;
        $item_rows = $application->getItems();
        $by_tid = array();
        foreach (is_array($item_rows) ? $item_rows : array() as $item_row) {
            if (!is_array($item_row)) {
                continue;
            }
            $tid = (int) ($item_row['tender_item_id'] ?? 0);
            if ($tid > 0) {
                $by_tid[$tid] = $item_row;
            }
        }

        $total = 0.0;
        $items = array();
        foreach ($notice_items as $tid => $meta) {
            if (!isset($by_tid[$tid])) {
                return null;
            }
            $src = $by_tid[$tid];
            if (!array_key_exists('price_per_unit', $src) || $src['price_per_unit'] === null || $src['price_per_unit'] === '') {
                return null;
            }
            $price = round((float) $src['price_per_unit'], 2);
            if ($price <= 0) {
                return null;
            }
            $qty_raw = $src['qty'] ?? ($meta['qty'] ?? null);
            if ($qty_raw === null || $qty_raw === '') {
                return null;
            }
            $qty = (float) $qty_raw;
            $line_total = round($qty * $price, 2);
            $total += $line_total;
            $unit = $src['unit'] ?? ($meta['unit'] ?? null);
            $items[] = array(
                'tender_item_id' => $tid,
                'name' => (string) ($meta['name'] ?? ''),
                'qty' => $qty_raw,
                'unit' => $unit,
                'price_per_unit' => $price,
                'vat_rate' => $src['vat_rate'] ?? ($meta['vat_rate'] ?? null),
                'line_total' => $line_total,
                'sort' => (int) ($meta['sort'] ?? 0),
            );
        }

        $submitted_at = trim((string) ($row['submitted_at'] ?? ''));
        $supplier = $this->serializeSupplierCompany((int) ($row['supplier_company_id'] ?? 0));

        return array(
            'application_id' => $application_id,
            'supplier' => $supplier,
            'submitted_at' => $submitted_at !== '' ? $submitted_at : null,
            'admission_status' => $admission,
            'total' => round($total, 2),
            'rank' => 0,
            'items' => $items,
        );
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    private function compareRankingTieBreak(array $a, array $b): int
    {
        $sa = (string) ($a['submitted_at'] ?? '');
        $sb = (string) ($b['submitted_at'] ?? '');
        if ($sa !== $sb) {
            if ($sa === '') {
                return 1;
            }
            if ($sb === '') {
                return -1;
            }

            return $sa <=> $sb;
        }

        return ((int) ($a['application_id'] ?? 0)) <=> ((int) ($b['application_id'] ?? 0));
    }

    /**
     * Competition-ранг: 1,2,2,4 при одинаковом значении.
     * Список уже отсортирован по возрастанию value_key.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function assignCompetitionRanks(array &$rows, string $value_key, string $rank_key): void
    {
        $prev = null;
        $rank = 0;
        $index = 0;
        foreach ($rows as &$row) {
            $index += 1;
            $value = $row[$value_key];
            if ($value !== $prev) {
                $rank = $index;
                $prev = $value;
            }
            $row[$rank_key] = $rank;
        }
        unset($row);
    }

    /**
     * @param list<array<string, mixed>> $candidates
     * @param array<int, array<string, mixed>> $notice_items
     */
    private function assignItemizedRanks(array &$candidates, array $notice_items): void
    {
        foreach ($notice_items as $tid => $_meta) {
            $entries = array();
            foreach ($candidates as $idx => $candidate) {
                foreach ((array) ($candidate['items'] ?? array()) as $item_idx => $item) {
                    if ((int) ($item['tender_item_id'] ?? 0) !== (int) $tid) {
                        continue;
                    }
                    $entries[] = array(
                        'candidate_idx' => $idx,
                        'item_idx' => $item_idx,
                        'price_per_unit' => (float) ($item['price_per_unit'] ?? 0),
                        'application_id' => (int) ($candidate['application_id'] ?? 0),
                        'submitted_at' => (string) ($candidate['submitted_at'] ?? ''),
                    );
                }
            }
            usort($entries, fn(array $a, array $b): int =>
                ($a['price_per_unit'] <=> $b['price_per_unit']) ?: $this->compareRankingTieBreak($a, $b)
            );
            $this->assignCompetitionRanks($entries, 'price_per_unit', 'rank');
            foreach ($entries as $entry) {
                $ci = (int) $entry['candidate_idx'];
                $ii = (int) $entry['item_idx'];
                if (!isset($candidates[$ci]['items'][$ii])) {
                    continue;
                }
                $candidates[$ci]['items'][$ii]['rank'] = (int) $entry['rank'];
            }
        }

        foreach ($candidates as &$candidate) {
            $items = (array) ($candidate['items'] ?? array());
            usort($items, function (array $a, array $b) {
                $sa = (int) ($a['sort'] ?? 0);
                $sb = (int) ($b['sort'] ?? 0);
                if ($sa !== $sb) {
                    return $sa <=> $sb;
                }

                return ((int) ($a['tender_item_id'] ?? 0)) <=> ((int) ($b['tender_item_id'] ?? 0));
            });
            foreach ($items as &$item) {
                unset($item['sort']);
            }
            unset($item);
            $candidate['items'] = array_values($items);
        }
        unset($candidate);
    }

    // Проверки и данные победителя

    /**
     * Заявки, участвующие в ranking и выборе победителя.
     * submitted + admission != rejected + viewAsBuyer.
     *
     * @return list<array{
     *   application: pb2bTenderApplication,
     *   row: array<string, mixed>,
     *   admission_status: string
     * }>
     */
    private function eligibleApplicationsForBuyer(pb2bTender $tender): array
    {
        $tender_id = (int) $tender->id;
        $out = array();
        foreach ($this->applicationsForTender($tender_id) as $application) {
            if (!$this->isEligibleForWinnerSelection($application, $tender_id)) {
                continue;
            }
            $row = $application->data;
            $admission = trim((string) ($row['admission_status'] ?? 'pending'));
            if ($admission === '') {
                $admission = 'pending';
            }
            $out[] = array(
                'application' => $application,
                'row' => $row,
                'admission_status' => $admission,
            );
        }

        return $out;
    }

    /**
     * Одна заявка в пуле победителя / ranking.
     */
    private function isEligibleForWinnerSelection(pb2bTenderApplication $application, int $tender_id): bool
    {
        if (!(int) $application->id || $tender_id <= 0) {
            return false;
        }
        $row = $application->data;
        if ((int) ($row['tender_id'] ?? 0) !== $tender_id) {
            return false;
        }
        if (!$application->isSubmitted()) {
            return false;
        }
        return trim((string) ($row['admission_status'] ?? '')) !== 'rejected';
    }

    /**
     * @throws waException
     */
    private function assertWinnerPriceRequest(pb2bTender $tender): void
    {
        if (pb2bTenderType::tryFromId((int) $tender->data['type']) !== pb2bTenderType::PRICE_REQUEST) {
            throw new waException(
                'Выбор победителя доступен только для запроса цен',
                pb2bHttpStatus::CONFLICT
            );
        }
    }

    /**
     * @throws waException
     */
    private function assertWinnerReviewStarted(pb2bTender $tender): void
    {
        $status_code = (pb2bTenderStatus::tryFromId((int) $tender->data['status'])?->value ?? '');
        if (!pb2bTenderStatus::isBuyerPriceVisible($status_code)) {
            throw new waException(
                'Сначала начните рассмотрение заявок',
                pb2bHttpStatus::CONFLICT
            );
        }
    }

    /**
     * @throws waException
     */
    private function assertWinnerDraftEditable(pb2bTender $tender): void
    {
        $this->assertWinnerReviewStarted($tender);
        $row = $tender->data;
        if (!empty($row['winner_selection_completed'])) {
            throw new waException(
                'Выбор победителя уже завершён',
                pb2bHttpStatus::CONFLICT
            );
        }
        if (!$tender->canSelectWinner()) {
            throw new waException(
                'Выбор победителя недоступен из текущего статуса',
                pb2bHttpStatus::CONFLICT
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function buildWinnerState(pb2bTender $tender, pb2bCompany $company): array
    {
        $row = $tender->data;
        $status_code = (pb2bTenderStatus::tryFromId((int) $tender->data['status'])?->value ?? '');
        $mode = $tender->getWinnerSelectionModeCode();
        $completed = !empty($row['winner_selection_completed']) ? 1 : 0;
        $finished_without = !empty($row['finished_without_winner']) ? 1 : 0;
        $reason = trim((string) ($row['finished_without_winner_reason'] ?? ''));
        $itemized = !empty($row['itemized_enabled']) ? 1 : 0;

        $can_edit = (int) (pb2bTenderPolicy::selectWinner($tender, $company) && $tender->canSelectWinner());

        $notice_items = $tender->getItems();
        $eligible_applications = $this->eligibleApplicationsForBuyer($tender);
        $awards = $this->collectWinnerAwards($eligible_applications, $notice_items, $mode);
        $can_complete = 0;
        if ($can_edit && $finished_without === 0) {
            $can_complete = $this->isWinnerDraftComplete($notice_items, $mode, $awards) ? 1 : 0;
        }

        $eligible = array();
        foreach ($eligible_applications as $entry) {
            $app_row = $entry['row'];
            $eligible[] = array(
                'application_id' => (int) $entry['application']->id,
                'supplier' => $this->serializeSupplierCompany((int) ($app_row['supplier_company_id'] ?? 0)),
                'admission_status' => $entry['admission_status'],
                'is_winner' => !empty($app_row['is_winner']) ? 1 : 0,
            );
        }

        return array(
            'tender_id' => (int) $tender->id,
            'status_code' => $status_code,
            'itemized_enabled' => $itemized,
            'winner_selection_mode' => $mode,
            'winner_selection_completed' => $completed,
            'finished_without_winner' => $finished_without,
            'finished_without_winner_reason' => $reason !== '' ? $reason : null,
            'can_edit' => $can_edit,
            'can_complete' => $can_complete,
            'awards' => $awards,
            'eligible' => $eligible,
        );
    }

    /**
     * @return array{application_id: ?int, items: list<array<string, mixed>>}
     */
    private function collectWinnerAwards(array $eligible_applications, array $notice_items, string $mode): array
    {
        $application_id = null;
        $items = array();
        $notice_names = array();
        foreach ($notice_items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $tid = (int) ($item['id'] ?? 0);
            if ($tid > 0) {
                $notice_names[$tid] = (string) ($item['name'] ?? '');
            }
        }

        foreach ($eligible_applications as $entry) {
            $app = $entry['application'];
            $app_row = $entry['row'];
            $aid = (int) $app->id;
            if ($mode === 'all' && !empty($app_row['is_winner'])) {
                $application_id = $aid;
            }
            if ($mode !== 'positional') {
                continue;
            }
            foreach ($app->getItems() as $item_row) {
                if (!is_array($item_row) || empty($item_row['is_winner'])) {
                    continue;
                }
                $tid = (int) ($item_row['tender_item_id'] ?? 0);
                if ($tid <= 0) {
                    continue;
                }
                $items[] = array(
                    'tender_item_id' => $tid,
                    'application_id' => $aid,
                    'name' => (string) ($notice_names[$tid] ?? ''),
                );
            }
        }

        return array(
            'application_id' => $application_id,
            'items' => $items,
        );
    }

    /**
     * @param array{application_id: ?int, items: list<array<string, mixed>>} $awards
     */
    private function isWinnerDraftComplete(
        array $notice_items,
        string $mode,
        array $awards
    ): bool {
        if ($mode === 'all') {
            return !empty($awards['application_id']);
        }
        if ($mode !== 'positional') {
            return false;
        }
        $notice_ids = array();
        foreach ($notice_items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $tid = (int) ($item['id'] ?? 0);
            if ($tid > 0) {
                $notice_ids[$tid] = true;
            }
        }
        if ($notice_ids === array()) {
            return false;
        }
        $covered = array();
        foreach ((array) ($awards['items'] ?? array()) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $tid = (int) ($row['tender_item_id'] ?? 0);
            $aid = (int) ($row['application_id'] ?? 0);
            if ($tid <= 0 || $aid <= 0 || !isset($notice_ids[$tid])) {
                continue;
            }
            if (isset($covered[$tid])) {
                return false;
            }
            $covered[$tid] = $aid;
        }

        return count($covered) === count($notice_ids);
    }

    private function clearAllWinnerFlags(pb2bTender $tender): void
    {
        $application_ids = array();
        foreach ($this->applicationsForTender((int) $tender->id) as $application) {
            $application_ids[] = (int) $application->id;
            $row = $application->data;
            if (!empty($row['is_winner'])) {
                unset($row['create_datetime'], $row['update_datetime']);
                $row['is_winner'] = 0;
                $row['_winner_via_service'] = 1;
                $saved = $application->save($row);
                if (!empty($saved['error'])) {
                    throw new waException(
                        (string) ($saved['message'] ?? 'Не удалось сбросить флаг победителя'),
                        pb2bHttpStatus::BAD_REQUEST
                    );
                }
            }
        }
        if (!$application_ids) {
            return;
        }
        $rows = (new pb2bTenderApplicationItemCollection(array('col' => array(
            'application_id' => array('simile' => 'IN', 'value' => $application_ids),
            'is_winner' => array('value' => 1),
        ))))->getCollection();
        foreach ($rows as $item_row) {
            $item_id = (int) $item_row['id'];
            $object = new pb2bTenderApplicationItem($item_id);
            $save_row = $item_row;
            unset($save_row['create_datetime'], $save_row['update_datetime']);
            $save_row['is_winner'] = 0;
            $save_row['_winner_via_service'] = 1;
            $saved = $object->save($save_row);
            if (!empty($saved['error'])) {
                throw new waException(
                    (string) ($saved['message'] ?? 'Не удалось сбросить флаг победителя позиции'),
                    pb2bHttpStatus::BAD_REQUEST
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $fields
     * @throws waException
     */
    private function saveTenderWinnerDraftFields(pb2bTender $tender, array $fields): void
    {
        $data = $tender->data;
        unset($data['create_datetime'], $data['update_datetime']);
        foreach ($fields as $key => $value) {
            $data[$key] = $value;
        }
        $data['_winner_via_service'] = 1;
        $saved = $tender->save($data);
        if (!empty($saved['error'])) {
            throw new waException(
                (string) ($saved['message'] ?? 'Не удалось сохранить параметры выбора победителя'),
                pb2bHttpStatus::BAD_REQUEST
            );
        }
    }

    /**
     * @return list<pb2bTenderApplication>
     */
    private function applicationsForTender(int $tender_id): array
    {
        $rows = (new pb2bTenderApplicationCollection('tender_id=' . $tender_id))->getCollection(array(
            'select' => array('id' => null),
        ));
        $out = array();
        foreach ($rows as $row) {
            $out[] = new pb2bTenderApplication((int) $row['id']);
        }

        return $out;
    }
}
