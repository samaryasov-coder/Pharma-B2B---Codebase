<?php

class pb2bFrontendApiBuyerPrequalApplicationDocumentFileController extends pb2bFrontendCabinetController
{
    protected function executeBuyer(): void
    {
        (new pb2bPrequalApplicationService())->downloadDocumentFromBuyer(
            waRequest::param('id', 0, waRequest::TYPE_INT),
            waRequest::param('application_id', 0, waRequest::TYPE_INT),
            waRequest::param('document_id', 0, waRequest::TYPE_INT),
            $this->context->company()
        );
        exit;
    }
}
