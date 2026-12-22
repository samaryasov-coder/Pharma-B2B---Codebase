<?php

class pb2bFrontendApiSupplierTenderSubmitController extends pb2bFrontendCabinetController
{
    public function executeSupplier(): void
    {
        $items = waRequest::post('items', null, waRequest::TYPE_ARRAY);
        if (!$items) throw new waException('Укажите цены по позициям тендера', pb2bHttpStatus::BAD_REQUEST);

        $tender_id = waRequest::param('id', 0, waRequest::TYPE_INT);
        $application = (new pb2bTenderApplicationService())->submit(
            $tender_id,
            $this->context->company(),
            $items,
            waRequest::post('documents', array(), waRequest::TYPE_ARRAY)
        );
        $this->success('Заявка подана', array(
            'application_id' => (int) $application->id,
            'application_url' => pb2bHelper::supplierTenderApplicationUrl($tender_id),
        ));
    }
}
