<?php

class pb2bFrontendApiSupplierTenderListController extends pb2bFrontendCabinetController
{
    public function executeSupplier(): void
    {
        $type = waRequest::get('type', null, waRequest::TYPE_STRING_TRIM);
        $dto = new pb2bSupplierTenderListDto(array(
            'search' => waRequest::get('search', '', waRequest::TYPE_STRING_TRIM),
            'type' => $type === '' ? null : $type,
        ));
        $items = (new pb2bTenderService())->listFromSupplier($this->context->company(), $dto);
        $this->success('', array('items' => pb2bSupplierTenderListResource::collection($items)));
    }
}
