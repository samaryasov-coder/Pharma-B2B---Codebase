<?php

class pb2bFrontendApiSupplierTenderApplicationCriterionSaveController extends pb2bFrontendCabinetController
{
    public function executeSupplier(): void
    {
        $answers = waRequest::post('criteria', null, waRequest::TYPE_ARRAY);
        if (!is_array($answers)) throw new waException('Не переданы ответы на критерии', pb2bHttpStatus::BAD_REQUEST);

        $this->success('Сохранено', (new pb2bTenderApplicationService())->saveCriteriaFromSupplier(
            waRequest::param('id', 0, waRequest::TYPE_INT),
            $this->context->company(),
            $answers
        ));
    }
}
