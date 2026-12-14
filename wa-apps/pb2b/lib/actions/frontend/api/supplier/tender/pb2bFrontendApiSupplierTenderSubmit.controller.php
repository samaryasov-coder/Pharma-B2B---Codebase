<?php

class pb2bFrontendApiSupplierTenderSubmitController extends pb2bFrontendCabinetController
{
    public function executeSupplier(): void
    {
        $this->success('Заявка подана', (new pb2bTenderApplicationService())->submit(
            waRequest::param('id', 0, waRequest::TYPE_INT),
            (int) $this->context->company()->id
        ));
    }
}
