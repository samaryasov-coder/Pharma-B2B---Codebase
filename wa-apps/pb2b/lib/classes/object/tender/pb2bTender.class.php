<?php

class pb2bTender extends pb2bWaproObject
{
    public function getStatus(): ?pb2bTenderStatus
    {
        return pb2bTenderStatus::tryFromId((int) ($this->data['status'] ?? 0));
    }

    public function getType(): ?pb2bTenderType
    {
        return pb2bTenderType::tryFromId((int) ($this->data['type'] ?? 0));
    }

    private function hasStatus(array $allowed): bool
    {
        return in_array($this->getStatus(), $allowed, true);
    }

    public function getApplications(): array
    {
        $collection = new pb2bTenderApplicationCollection('tender_id=' . (int) $this->id);
        return $collection->getCollection(array(
            'key' => false,
            'select' => array('id' => null, 'status' => null, 'submitted_at' => null),
            'order' => array('submitted_at' => 'DESC', 'id' => 'DESC'),
        ));
    }

    //выдаёт свою компанию организатора 
    public function getOrganizer(): ?pb2bCompany
    {
        $company = new pb2bCompany((int) ($this->data['organizer_company_id'] ?? 0));
        return $company->id ? $company : null;
    }
    /** Находит заявку поставщика на этот тендер или возвращает null. */
    public function getApplicationBySupplier(int $company_id): ?pb2bTenderApplication
    {
        $application = (new pb2bTenderApplicationModel())->getByField(array(
            'tender_id' => (int) $this->id,
            'supplier_company_id' => $company_id,
        ));
        return $application ? new pb2bTenderApplication((int) $application['id']) : null;
    }

    // получение доп данных тендера
    public function getDocuments(?string $kind = null): array
    {
        return (new pb2bTenderDocumentCollection())->getByTenderId((int) $this->id, $kind);
    }

    public function getItems(bool $hide_price = false): array
    {
        return (new pb2bTenderItemCollection())->getByTenderId((int) $this->id, $hide_price);
    }

    public function getClassifiers(): array
    {
        return (new pb2bTenderClassifierCollection())->getByTenderId((int) $this->id);
    }

    public function getInvitations(): array
    {
        return (new pb2bTenderInvitationCollection())->getByTenderId((int) $this->id);
    }
    
    public function getCriteria(): array
    {
        return (new pb2bTenderCriterionCollection())->getByTenderId((int) $this->id);
    }

    protected function preSave(array &$data): array
    {
        $status_via_service = !empty($data['_status_via_service']);
        $winner_via_service = !empty($data['_winner_via_service']);
        unset($data['_status_via_service'], $data['_wizard_step'], $data['_winner_via_service']);
        if (!empty($this->id) && array_key_exists('status', $data) && !$status_via_service) {
            $new_status = (int) $data['status'];
            $old_status = (int) ($this->data['status'] ?? 0);
            if ($new_status !== $old_status && wa()->getEnv() !== 'backend') {
                return array('error' => true, 'message' => 'Смена статуса доступна через публикацию или согласование');
            }
        }

        if (empty($this->id)) {
            foreach (array('is_private', 'retendering_enabled', 'itemized_enabled', 'approval_required', 'is_deleted') as $flag) {
                if (!array_key_exists($flag, $data)) {
                    $data[$flag] = 0;
                }
            }
            $none_id = self::winnerSelectionModeCodeToId('none');
            if ($none_id <= 0) {
                $none_id = 1;
            }
            if (!array_key_exists('winner_selection_mode', $data) || (int) $data['winner_selection_mode'] <= 0) {
                $data['winner_selection_mode'] = $none_id;
            }
            if (!array_key_exists('winner_selection_completed', $data)) {
                $data['winner_selection_completed'] = 0;
            }
            if (!array_key_exists('finished_without_winner', $data)) {
                $data['finished_without_winner'] = 0;
            }
            if (!array_key_exists('finished_without_winner_reason', $data)) {
                $data['finished_without_winner_reason'] = null;
            }
        } elseif (!$winner_via_service) {
            // Wizard/обычный save не должен затирать решение по победителю.
            foreach (array(
                'winner_selection_mode',
                'winner_selection_completed',
                'finished_without_winner',
                'finished_without_winner_reason',
            ) as $winner_field) {
                if (array_key_exists($winner_field, $this->data)) {
                    $data[$winner_field] = $this->data[$winner_field];
                }
            }
        } else {
            if (array_key_exists('winner_selection_mode', $data)) {
                $mode_id = (int) $data['winner_selection_mode'];
                $by_id = (array) pb2bWaproHelper::getConfigOption('tender_winner_selection_modes', 'id');
                if ($mode_id <= 0 || empty($by_id[$mode_id])) {
                    return array('error' => true, 'message' => 'Неверный режим выбора победителя');
                }
                $data['winner_selection_mode'] = $mode_id;
            }
            if (array_key_exists('winner_selection_completed', $data)) {
                $data['winner_selection_completed'] = !empty($data['winner_selection_completed']) ? 1 : 0;
            }
            if (array_key_exists('finished_without_winner', $data)) {
                $data['finished_without_winner'] = !empty($data['finished_without_winner']) ? 1 : 0;
            }
            if (array_key_exists('finished_without_winner_reason', $data)) {
                $reason = trim((string) ($data['finished_without_winner_reason'] ?? ''));
                $data['finished_without_winner_reason'] = $reason !== '' ? $reason : null;
            }
        }
        if (array_key_exists('submission_form', $data) && $data['submission_form'] === '') {
            $data['submission_form'] = null;
        }
        if (empty($this->id)) {
            $draft_id = pb2bTenderStatus::DRAFT->id();
            if (empty($data['status'])) {
                $data['status'] = $draft_id;
            }
            if (empty($data['currency'])) {
                $data['currency'] = 'RUB';
            }
        }

        $type_check = $this->applyTypeRules($data);
        if ($type_check !== null) {
            return $type_check;
        }

        $tender_fields = pb2bWaproHelper::getFields('tender');
        if (!is_array($tender_fields)) {
            $tender_fields = array();
        }
        foreach (array('start_at', 'end_at', 'opening_at', 'docs_end_at', 'published_at') as $dt_field) {
            if (!array_key_exists($dt_field, $data)) {
                continue;
            }
            $value = $data[$dt_field];
            if (is_scalar($value) && trim((string) $value) === '') {
                $value = null;
            }
            list($ok, $mysql_dt) = pb2bWaproHelper::normalizeDatetimeValueForMysql($value);
            if (!$ok) {
                $label = isset($tender_fields[$dt_field]['name']) ? $tender_fields[$dt_field]['name'] : $dt_field;

                return array(
                    'error' => true,
                    'message' => 'поле "'.$label.'" должно быть пустым или корректной датой/временем',
                );
            }
            $data[$dt_field] = $mysql_dt;
        }

        if (!empty($data['end_at'])) {
            $end = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $data['end_at'], new DateTimeZone('Europe/Moscow'));
            if ($end && $end->getTimestamp() <= time()) {
                throw new pb2bValidationException(
                    'Конечный срок подачи заявок должен быть позже текущего времени',
                    array(array(
                        'step' => 'purchase_params',
                        'field' => 'end_at',
                        'message' => 'Выберите время позже текущего',
                    )),
                    pb2bHttpStatus::BAD_REQUEST
                );
            }
        }

        return parent::preSave($data);
    }

    protected function afterSave(array &$result): void
    {
        parent::afterSave($result);
        if (empty($result['error']) && !empty($result['new'])) {
            $result['dispatch_url'] = '#/tender/edit/id='.$this->id;
        }
    }

    //Проверят можно ли подать заявку и выдаёт исключение если нет
    public function assertApplicationOpen(): void
    {
        if ($this->getStatus() !== pb2bTenderStatus::PUBLISHED)
            throw new waException('Приём заявок закрыт', pb2bHttpStatus::CONFLICT);

        if (!$this->isApplicationDeadlineOpen()) throw new waException('Срок подачи заявок истёк', pb2bHttpStatus::CONFLICT);
    }

    //Проверяет, открыт ли срок подачи заявок. Время end_at в базе указано по Москве.
    public function isApplicationDeadlineOpen(?DateTimeInterface $now = null): bool
    {
        $datetime = trim((string) ($this->data['end_at'] ?? ''));
        if ($datetime === '' || strpos($datetime, '0000-00-00') === 0) return true;

        list($valid, $normalized) = pb2bWaproHelper::normalizeDatetimeValueForMysql($datetime);
        if (!$valid || !$normalized) return true;

        $end = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $normalized, new DateTimeZone('Europe/Moscow'));
        if (!$end) return true;

        return $end->getTimestamp() > ($now ? $now->getTimestamp() : time());
    }

    public function isVisibleToSupplier(): bool
    {
        if (!(int) $this->id || !empty($this->data['is_deleted'])) return false;
        return in_array((int) ($this->data['status'] ?? 0), pb2bTenderStatus::supplierVisibleIds(), true);
    }

    public function canEdit(): bool
    {
        if (!(int) $this->id || !empty($this->data['is_deleted']))  return false;

        $status = $this->getStatus();
        $type = $this->getType();
        if ($status !== pb2bTenderStatus::DRAFT && !($type === pb2bTenderType::PRICE_REQUEST && $status === pb2bTenderStatus::PUBLISHED)) {
            return false;
        }
        if ($status !== pb2bTenderStatus::DRAFT && !$this->isApplicationDeadlineOpen()) {
            return false;
        }

        $counts_by_tender = (new pb2bTenderApplicationCollection())->applicationCountsByTenderIds(array((int) $this->id));
        $counts = $counts_by_tender[(int) $this->id];

        return $counts[pb2bTenderApplication::STATUS_SUBMITTED] + $counts[pb2bTenderApplication::STATUS_WITHDRAWN] === 0;
    }

    

    // проверка есть ли у этого тендера эта приглашённая компания
    public function hasInvitationFromSupplier(int $company_id): bool
    {
        if ((int) $this->id <= 0 || $company_id <= 0) return false;
        $invitations = (new pb2bTenderInvitationCollection(array('col' => array(
            'tender_id' => array('value' => (int) $this->id),
            'supplier_company_id' => array('value' => $company_id),
        ))))->getCollection(array(
            'key' => false,
            'select' => array('id' => null),
            'limit' => 1,
        ));
        return !empty($invitations);
    }

    /** Определяет есть ли не ценовые критерии. */
    public function hasCriteria(): bool
    {
        return (new pb2bTenderCriterionModel())->existsByField('tender_id', $this->id);
    }

    /** Определяет необходимо ли поставщику проходить одобрение. */
    public function isApprovalRequired(): bool
    {
        return !empty($this->data['approval_required']);
    }

    /** Определяет по текущему статусу, началось ли рассмотрение заявок. */
    public function isReviewStarted(): bool
    {
        return $this->hasStatus(pb2bTenderStatus::reviewStartedStatuses());
    }

    /** Определяет по текущему статусу, можно ли начать рассмотрение заявок. */
    public function canStartReview(): bool
    {
        if ($this->getType() !== pb2bTenderType::PRICE_REQUEST) return false;

        $status = $this->getStatus();
        if ($status === pb2bTenderStatus::OPENING_APPLICATIONS) return true;

        return $status === pb2bTenderStatus::PUBLISHED && !$this->isApplicationDeadlineOpen();
    }

    public function canSelectWinner(): bool
    {
        if (!empty($this->data['winner_selection_completed'])) return false;
        $status = $this->getStatus();
        return $status === pb2bTenderStatus::REVIEW_AND_ADMISSION || $status === pb2bTenderStatus::EVALUATION;
    }

    // это как-то связано с сохранением тендера, долгая цепочка пока не переделывал но очень бы хотелось
    private function applyTypeRules(array &$data): ?array
    {
        $type_id = array_key_exists('type', $data)
            ? (int) $data['type']
            : (int) ($this->data['type'] ?? 0);
        if ($type_id <= 0) {
            if (empty($this->id)) {
                return array('error' => true, 'message' => 'Не указан тип процедуры');
            }
            return null;
        }

        $types_by_id = (array) pb2bWaproHelper::getConfigOption('tender_types', 'id');
        $type_row = $types_by_id[$type_id] ?? null;
        if (empty($type_row['code'])) {
            return array('error' => true, 'message' => 'Неверный тип процедуры');
        }

        $type_code = (string) $type_row['code'];
        return $this->enforceOptionsForTypeCode($type_code, $data);
    }
// это как-то связано с сохранением тендера, долгая цепочка пока не переделывал но очень бы хотелось
    private function typeForbidsRetenderingAndItemized(string $type_code): bool
    {
        return in_array($type_code, array(
            pb2bTenderType::QUICK_PURCHASE->value,
            pb2bTenderType::SINGLE_SUPPLIER->value,
            pb2bTenderType::AUCTION->value,
        ), true);
    }
// это как-то связано с сохранением тендера, долгая цепочка пока не переделывал но очень бы хотелось
    private function enforceOptionsForTypeCode(string $type_code, array &$data): ?array
    {
        $type = pb2bTenderType::tryFrom($type_code);
        if ($type === null) {
            return array('error' => true, 'message' => 'Неверный тип процедуры');
        }

        switch ($type) {
            case pb2bTenderType::QUICK_PURCHASE:
            case pb2bTenderType::SINGLE_SUPPLIER:
            case pb2bTenderType::PRICE_REQUEST:
            case pb2bTenderType::PROPOSAL_REQUEST:
            case pb2bTenderType::AUCTION:
                if ($this->typeForbidsRetenderingAndItemized($type_code)) {
                    $flag_error = $this->rejectForbiddenOptionFlags($data);
                    if ($flag_error !== null) {
                        return $flag_error;
                    }
                    $this->clearForbiddenOptionFlagsIfTouched($data);
                }
                break;

            default:
                return array('error' => true, 'message' => 'Неверный тип процедуры');
        }

        if ($type === pb2bTenderType::SINGLE_SUPPLIER) {
            $company_id = (int) ($data['single_supplier_company_id'] ?? $this->data['single_supplier_company_id'] ?? 0);
            $reason = trim((string) ($data['single_supplier_reason'] ?? $this->data['single_supplier_reason'] ?? ''));
            if ($company_id <= 0) {
                return array('error' => true, 'message' => 'Укажите поставщика для закупки у единственного поставщика');
            }
            if ($reason === '') {
                return array('error' => true, 'message' => 'Укажите обоснование закупки у единственного поставщика');
            }
        }

        return null;
    }
// это как-то связано с сохранением тендера, долгая цепочка пока не переделывал но очень бы хотелось
    private function rejectForbiddenOptionFlags(array $data): ?array
    {
        if (array_key_exists('retendering_enabled', $data) && !empty($data['retendering_enabled'])) {
            return array('error' => true, 'message' => 'Переторжка недоступна для выбранного типа процедуры');
        }
        if (array_key_exists('itemized_enabled', $data) && !empty($data['itemized_enabled'])) {
            return array('error' => true, 'message' => 'Попозиционная закупка недоступна для выбранного типа процедуры');
        }
        return null;
    }
// это как-то связано с сохранением тендера, долгая цепочка пока не переделывал но очень бы хотелось
    private function clearForbiddenOptionFlagsIfTouched(array &$data): void
    {
        if (!array_key_exists('type', $data)
            && !array_key_exists('retendering_enabled', $data)
            && !array_key_exists('itemized_enabled', $data)) {
            return;
        }
        $data['retendering_enabled'] = 0;
        $data['itemized_enabled'] = 0;
    }
   // TODO это не должно тут быть!! 
    public function findDuplicateNumber(string $number, int $organizer_company_id): bool
    {
        if ($number === '' || $organizer_company_id <= 0) {
            return false;
        }
        $model = new pb2bTenderModel();
        $row = $model->getByField(array(
            'number' => $number,
            'organizer_company_id' => $organizer_company_id,
        ));
        if (empty($row['id'])) {
            return false;
        }
        return (int) $row['id'] !== (int) $this->id;
    }

    // winnerSelection // TODO для этого всего же есть конфиг или словарь должен быть ну и гадость 

    // TODO переделать 
    /** Codes словаря tender_winner_selection_modes (в БД — id). */
    public static function winnerSelectionModeIdToCode(int $id): string
    {
        if ($id <= 0) {
            return 'none';
        }
        $by_id = (array) pb2bWaproHelper::getConfigOption('tender_winner_selection_modes', 'id');
        $code = trim((string) ($by_id[$id]['code'] ?? ''));

        return $code !== '' ? $code : 'none';
    }

    // TODO переделать 
    /**
     * Code → id словаря. Неизвестный / пустой code → 0 (сервис отдаёт 400).
     */
    public static function winnerSelectionModeCodeToId(string $code): int
    {
        $code = trim($code);
        if ($code === '') {
            return 0;
        }
        $by_code = (array) pb2bWaproHelper::getConfigOption('tender_winner_selection_modes', 'code');
        if (empty($by_code[$code]['id'])) {
            return 0;
        }

        return (int) $by_code[$code]['id'];
    }

    public function getWinnerSelectionModeId(): int
    {
        return (int) ($this->data['winner_selection_mode'] ?? 0);
    }

    public function getWinnerSelectionModeCode(): string
    {
        return self::winnerSelectionModeIdToCode($this->getWinnerSelectionModeId());
    }
}
