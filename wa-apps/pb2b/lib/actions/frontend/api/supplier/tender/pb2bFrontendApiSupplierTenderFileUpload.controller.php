<?php

class pb2bFrontendApiSupplierTenderFileUploadController extends pb2bFrontendCabinetController
{
    public function executeSupplier(): void
    {
        $tender_id = waRequest::param('id', 0, waRequest::TYPE_INT);
        $result = (new pb2bTenderApplicationService())->uploadFile(
            $tender_id,
            (int) $this->context->company()->id,
            waRequest::file('file')
        );

        $this->success('Файл загружен', array(
            'tender_id' => $tender_id,
            'file_link_id' => (int) ($result['file_link_id'] ?? 0),
            'filename' => (string) ($result['filename'] ?? ''),
            'size' => (int) ($result['size'] ?? 0),
            'ext' => (string) ($result['ext'] ?? ''),
        ));
    }
}
