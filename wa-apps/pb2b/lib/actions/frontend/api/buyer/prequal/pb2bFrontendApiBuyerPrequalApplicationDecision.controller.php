<?php

class pb2bFrontendApiBuyerPrequalApplicationDecisionController extends pb2bFrontendCabinetController
{
    protected function executeBuyer(): void
    {
        if (waRequest::method() !== 'post') throw new waException('Сохранение решения требует POST', pb2bHttpStatus::METHOD_NOT_ALLOWED);

        (new pb2bPrequalApplicationService())->decideFromBuyer(
            waRequest::param('id', 0, waRequest::TYPE_INT),
            waRequest::param('application_id', 0, waRequest::TYPE_INT),
            $this->context->company(),
            $this->context->contact(),
            waRequest::post('decision', '', waRequest::TYPE_STRING),
            waRequest::post('comment', '', waRequest::TYPE_STRING)
        );
        $this->success('Решение сохранено');
    }
}
