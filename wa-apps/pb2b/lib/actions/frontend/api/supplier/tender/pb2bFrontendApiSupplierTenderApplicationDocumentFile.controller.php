<?php

class pb2bFrontendApiSupplierTenderApplicationDocumentFileController extends pb2bFrontendCabinetController
{
    use pb2bFrontendApiSupplierTenderTrait;

    public function executeSupplier(): void
    {
        $this->assertSupplierCompanySelected();
        $this->applicationService()->downloadDocumentFileForSupplier(
            $this->requireTenderId(),
            waRequest::param('application_id', 0, waRequest::TYPE_INT),
            waRequest::param('document_id', 0, waRequest::TYPE_INT),
            $this->context->company()
        );
    }
}
