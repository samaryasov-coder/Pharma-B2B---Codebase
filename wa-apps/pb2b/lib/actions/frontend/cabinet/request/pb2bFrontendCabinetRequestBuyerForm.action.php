<?php
class pb2bFrontendCabinetRequestBuyerFormAction extends pb2bFrontendCabinetBuyerFormAction
{
    protected string $module = 'request';

    public function rejectAction()
    {
        $request_id = waRequest::post('request_id', 0, waRequest::TYPE_INT);
        $service = new pb2bDocflowRequestService();
        $request = $service->getRequestForReview($request_id, (int) $this->context->company()->id);
        $this->view->assign('request_items', $request->getItems());
    }
}
