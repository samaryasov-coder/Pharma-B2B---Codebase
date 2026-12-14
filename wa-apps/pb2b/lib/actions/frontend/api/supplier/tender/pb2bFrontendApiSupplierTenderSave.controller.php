<?php

class pb2bFrontendApiSupplierTenderSaveController extends pb2bFrontendCabinetController
{
    public function executeSupplier(): void
    {
        $this->success('Сохранено', (new pb2bTenderApplicationService())->save(
            waRequest::param('id', 0, waRequest::TYPE_INT),
            (int) $this->context->company()->id,
            new pb2bTenderApplicationDto(waRequest::post('data', array(), waRequest::TYPE_ARRAY))
        ));
    }
}
