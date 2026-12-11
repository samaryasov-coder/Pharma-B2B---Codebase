<?php

class pb2bFrontendApiBuyerPrequalCompleteController extends pb2bFrontendCabinetController
{
    protected function executeBuyer(): void
    {
        if (waRequest::method() !== 'post') throw new waException('Завершение предквалификации требует POST', pb2bHttpStatus::METHOD_NOT_ALLOWED);

        (new pb2bPrequalService())->completeFromBuyer(
            waRequest::param('id', 0, waRequest::TYPE_INT),
            $this->context->company()
        );
        $this->success('Предквалификация завершена');
    }
}
