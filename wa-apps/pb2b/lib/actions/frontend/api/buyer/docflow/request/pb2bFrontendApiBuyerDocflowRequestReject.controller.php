<?php
class pb2bFrontendApiBuyerDocflowRequestRejectController extends pb2bFrontendCabinetController
{
    public function executeAction()
    {
        if (waRequest::method() !== 'post') throw new waException('Требуется POST', pb2bHttpStatus::METHOD_NOT_ALLOWED);

        $request_id = waRequest::post('id', 0, waRequest::TYPE_INT);
        $reasons = array();
        foreach (waRequest::post('files', array(), waRequest::TYPE_ARRAY) as $file) {
            $id = (int) ($file['id'] ?? 0);
            $comment = is_string($file['comment'] ?? null) ? trim($file['comment']) : '';
            if (!$id || isset($reasons[$id]) || $comment === '' || mb_strlen($comment) > 300)
                throw new waException('Укажите причину для каждого выбранного документа (до 300 символов)', pb2bHttpStatus::BAD_REQUEST);
            $reasons[$id] = $comment;
        }

        $service = new pb2bDocflowRequestService();
        $service->rejectFromReviewer($request_id, (int) $this->context->company()->id, $reasons);
        $this->success('Запрос на одобрение отклонён');
    }
}
