<?php

class pb2bTenderApplication extends pb2bWaproObject
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_SUBMITTED = 'submitted';
    public const STATUS_WITHDRAWN = 'withdrawn';
    public const STATUS_ADMITTED = 'admitted';
    public const STATUS_REJECTED = 'rejected';

    public function __construct(?int $id = null)
    {
        $this->class_name = 'tender_application';
        $this->model = new pb2bTenderApplicationModel();
        parent::__construct($id);
    }

    public function getItems(): array
    {
        return (new pb2bTenderApplicationItemCollection())->getByApplicationId((int) $this->id);
    }

    public function getDocuments(): array
    {
        return (new pb2bTenderApplicationDocumentCollection())->getByApplicationId((int) $this->id);
    }

    public function getCriteria(): array
    {
        $rows = (new pb2bTenderApplicationCriterionCollection())->getByApplicationId((int) $this->id);
        return array_map(static function (array $row): pb2bTenderApplicationCriterion {
            $answer = new pb2bTenderApplicationCriterion((int) $row['id']);
            $answer->setField('file_name', $row['file_name']);
            return $answer;
        }, $rows);
    }

    public function getStatus(): ?pb2bTenderApplicationStatus
    {
        return pb2bTenderApplicationStatus::tryFrom($this->getStatusCode());
    }

    public function getStatusCode(): string
    {
        return trim((string) ($this->data['status'] ?? ''));
    }

    public static function isAllowedStatus(string $code): bool
    {
        return pb2bTenderApplicationStatus::tryFrom($code) !== null;
    }

    public static function isAllowedApprovalStatus(string $code): bool
    {
        return isset(pb2bWaproHelper::getConfigOption('tender_application_approval_statuses', 'code')[$code]);
    }

    public static function isAllowedQualificationStatus(string $code): bool
    {
        return isset(pb2bWaproHelper::getConfigOption('tender_application_qualification_statuses', 'code')[$code]);
    }

    public static function isAllowedAdmissionStatus(string $code): bool
    {
        return isset(pb2bWaproHelper::getConfigOption('tender_application_admission_statuses', 'code')[$code]);
    }

    public function isSubmitted(): bool
    {
        return in_array($this->getStatusCode(), pb2bTenderApplicationStatus::submittedStatuses(), true);
    }

    public function canSubmit(): bool
    {
        return (int) $this->id > 0 && $this->getStatusCode() === self::STATUS_DRAFT;
    }

    public function canEdit(): bool
    {
        return $this->getStatusCode() === self::STATUS_DRAFT || $this->isSubmitted();
    }

    //TODO переделать под системный дизайн код 
    private function canChangeInTender(pb2bTender $tender): bool
    {
        return (int) $this->id > 0
            && (int) $this->data['tender_id'] === (int) $tender->id
            && pb2bTenderStatus::tryFromId((int) $tender->data['status']) === pb2bTenderStatus::PUBLISHED
            && $tender->isApplicationDeadlineOpen();
    }

    public function canWithdraw(?pb2bTender $tender = null): bool
    {
        return (int) ($this->id ?? 0) > 0
            && ($tender === null || $this->canChangeInTender($tender))
            && pb2bTenderApplicationStatusService::isAllowedTransition($this->getStatusCode(), self::STATUS_WITHDRAWN);
    }

    /**
     * @return array{error: bool, message?: string}
     */
    public function applySubmit(?int $docflow_request_id = null): array
    {
        if (!$this->canSubmit()) return array('error' => true, 'message' => 'Нельзя подать заявку');

        $data = $this->data;
        $data['status'] = self::STATUS_SUBMITTED;
        $data['docflow_request_id'] = $docflow_request_id;
        $data['submitted_at'] = date('Y-m-d H:i:s');

        return $this->save($data);
    }

    /**
     * @return array{error: bool, message?: string}
     */
    public function applyWithdraw(): array
    {
        if (!$this->canWithdraw()) return array('error' => true, 'message' => 'Нельзя отозвать заявку');
        $data = $this->data;
        $data['status'] = self::STATUS_WITHDRAWN;
        $data['withdrawn_at'] = date('Y-m-d H:i:s');

        return $this->save($data);
    }

    public function linkApprovalRequest(pb2bDocflowRequest $request): void
    {
        $data = array('docflow_request_id' => (int) $request->id);
        if (!$this->model->updateByField(array('id' => $this->id, 'status' => self::STATUS_DRAFT), $data))
            throw new waException('Не удалось связать заявку с запросом одобрения', pb2bHttpStatus::CONFLICT);
        $this->data['docflow_request_id'] = (int) $request->id;
    }

    public function isCriteriaStepCompleted(): bool
    {
        return !empty($this->data['criteria_status']);
    }

    public function markCriteriaCompleted(): array
    {
        if (!$this->id) return array('error' => true, 'message' => 'Заявка не найдена');

        $data = array('criteria_status' => 1);
        if (isset($this->model->fields['update_datetime'])) $data['update_datetime'] = date('Y-m-d H:i:s');
        if (!$this->model->updateById($this->id, $data)) return array('error' => true, 'message' => 'Не удалось отметить критерии заполненными');
        foreach ($data as $field => $value) $this->data[$field] = $value;

        return array('error' => false);
    }

    protected function preSave(array &$data): array
    {
        if ($this->id) {
            unset($data['criteria_status']);
        } elseif (isset($data['criteria_status']) && (string) $data['criteria_status'] !== '0') {
            return array('error' => true, 'message' => 'Начальный статус критериев должен быть 0 или пустым');
        }

        $data['tender_id'] = (int) ($data['tender_id'] ?? 0);
        $data['supplier_company_id'] = (int) ($data['supplier_company_id'] ?? 0);
        $data['status'] = trim((string) ($data['status'] ?? ''));
        $data['qualification_status'] = trim((string) ($data['qualification_status'] ?? ''));
        $data['admission_status'] = trim((string) ($data['admission_status'] ?? ''));

        $winner_via_service = !empty($data['_winner_via_service']);
        unset($data['_winner_via_service']);
        if (empty($this->id)) {
            $data['is_winner'] = !empty($data['is_winner']) ? 1 : 0;
        } elseif (!$winner_via_service) {
            $data['is_winner'] = !empty($this->data['is_winner']) ? 1 : 0;
        } else {
            $new_winner = !empty($data['is_winner']) ? 1 : 0;
            $old_winner = !empty($this->data['is_winner']) ? 1 : 0;
            if ($new_winner !== $old_winner && $this->isTenderWinnerSelectionCompleted((int) $data['tender_id'])) {
                return array('error' => true, 'message' => 'Выбор победителя уже завершён');
            }
            $data['is_winner'] = $new_winner;
        }

        if (empty($this->id)) {
            if ($data['status'] === '') {
                $data['status'] = self::STATUS_DRAFT;
            }
            if ($data['qualification_status'] === '') {
                $data['qualification_status'] = 'pending';
            }
            if ($data['admission_status'] === '') {
                $data['admission_status'] = 'pending';
            }
        }

        if ($data['tender_id'] <= 0) {
            return array('error' => true, 'message' => 'Не указан тендер');
        }
        if ($data['supplier_company_id'] <= 0) {
            return array('error' => true, 'message' => 'Не указана компания-поставщик');
        }
        if (!self::isAllowedStatus($data['status'])) {
            return array('error' => true, 'message' => 'Неверный статус заявки');
        }
        if (!self::isAllowedQualificationStatus($data['qualification_status'])) {
            return array('error' => true, 'message' => 'Неверный статус квалификации');
        }
        if (!self::isAllowedAdmissionStatus($data['admission_status'])) {
            return array('error' => true, 'message' => 'Неверный статус допуска');
        }

        if (empty($this->id)) {
            if ($data['status'] !== self::STATUS_DRAFT) {
                return array('error' => true, 'message' => 'Новая заявка создаётся только как черновик');
            }
        } else {
            $from = $this->getStatusCode();
            if ($from !== '' && !pb2bTenderApplicationStatusService::isAllowedTransition($from, $data['status'])) {
                return array('error' => true, 'message' => 'Недопустимый переход статуса заявки');
            }
        }

        $existing = $this->model->getByField(array(
            'tender_id' => $data['tender_id'],
            'supplier_company_id' => $data['supplier_company_id'],
        ));
        $existing_id = is_array($existing) ? (int) ($existing['id'] ?? 0) : 0;
        if ($existing_id > 0 && $existing_id !== (int) ($this->id ?? 0)) {
            return array('error' => true, 'message' => 'Заявка этой компании на тендер уже есть');
        }

        return parent::preSave($data);
    }

    private function isTenderWinnerSelectionCompleted(int $tender_id): bool
    {
        if ($tender_id <= 0) {
            return false;
        }
        $tender = new pb2bTender($tender_id);
        if (!(int) $tender->id) {
            return false;
        }

        return !empty($tender->data['winner_selection_completed']);
    }
}
