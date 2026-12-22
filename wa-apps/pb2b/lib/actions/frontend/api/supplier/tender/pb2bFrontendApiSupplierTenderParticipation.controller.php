<?php

class pb2bFrontendApiSupplierTenderParticipationController extends pb2bFrontendCabinetController
{
    public function executeSupplier(): void
    {
        $step = pb2bTenderParticipationStep::tryFrom(waRequest::post('step', '', waRequest::TYPE_STRING_TRIM));
        $section = $step === pb2bTenderParticipationStep::PROPOSAL
            ? waRequest::post('section', 'positions', waRequest::TYPE_STRING_TRIM)
            : null;

        $tender_id = waRequest::param('id', 0, waRequest::TYPE_INT);
        $company = $this->context->company();
        $service = new pb2bTenderApplicationService();

        $data = match (array($step, $section)) {
            array(pb2bTenderParticipationStep::CRITERIA, null) => $this->criteriaResponse($service->getParticipationCriteria($tender_id, $company)),
            array(pb2bTenderParticipationStep::APPROVAL, null) => $this->approvalResponse($service->getParticipationApproval($tender_id, $company)),
            array(pb2bTenderParticipationStep::QUALIFICATION, null) => $service->getParticipationQualification($tender_id, $company),
            array(pb2bTenderParticipationStep::PROPOSAL, 'positions') => $this->positionsResponse($service->getParticipationPositions($tender_id, $company)),
            array(pb2bTenderParticipationStep::PROPOSAL, 'documents') => $this->documentsResponse($service->getParticipationDocuments($tender_id, $company)),
            array(null, null) => throw new waException('Этап недоступен', pb2bHttpStatus::BAD_REQUEST),
            default => throw new waException('Неизвестный раздел предложения', pb2bHttpStatus::BAD_REQUEST),
        };

        $this->success('', $data);
    }

    private function criteriaResponse(array $data): array
    {
        $data['criteria'] = pb2bTenderCriterionResource::collection($data['criteria']);
        $data['answers'] = pb2bTenderApplicationCriterionResource::collection($data['answers']);

        return $data;
    }

    private function approvalResponse(array $data): array
    {
        if (!$data['available']) return $data;

        $data['request_items'] = pb2bDocflowRequestItemResource::collection($data['request_items']);

        return $data;
    }

    private function positionsResponse(array $data): array
    {
        if (!$data['available']) return $data;

        $data['items'] = pb2bTenderItemResource::collection($data['items']);
        $data['saved_items'] = pb2bTenderApplicationItemResource::collection($data['saved_items']);
        $data['saved_documents'] = pb2bTenderApplicationDocumentResource::collection($data['saved_documents']);

        return $data;
    }

    private function documentsResponse(array $data): array
    {
        if (!$data['available']) return $data;

        $data['documents'] = pb2bTenderDocumentResource::collection($data['documents']);
        $data['saved_documents'] = pb2bTenderApplicationDocumentResource::collection($data['saved_documents']);

        return $data;
    }
}
