<?php

class pb2bFrontendApiSupplierTenderWithdrawController extends pb2bFrontendCabinetController
{
    public function executeSupplier(): void
    {
        $this->success('Заявка отозвана', (new pb2bTenderApplicationService())->withdraw(
            waRequest::param('id', 0, waRequest::TYPE_INT),
            (int) $this->context->company()->id
        ));
    }
}
