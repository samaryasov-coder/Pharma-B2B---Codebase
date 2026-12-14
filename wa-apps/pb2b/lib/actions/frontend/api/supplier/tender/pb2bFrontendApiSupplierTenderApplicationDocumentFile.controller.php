<?php

class pb2bFrontendApiSupplierTenderApplicationDocumentFileController extends pb2bFrontendCabinetController
{
    public function executeSupplier(): void
    {
        (new pb2bTenderApplicationService())->downloadDocumentFileForSupplier(
            waRequest::param('id', 0, waRequest::TYPE_INT),
            waRequest::param('application_id', 0, waRequest::TYPE_INT),
            waRequest::param('document_id', 0, waRequest::TYPE_INT),
            $this->context->company()
        );
    }
}
