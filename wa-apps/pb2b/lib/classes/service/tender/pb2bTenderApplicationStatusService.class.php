<?php

class pb2bTenderApplicationStatusService
{
    public static function isAllowedTransition(string $from, string $to): bool
    {
        $from_status = pb2bTenderApplicationStatus::tryFrom($from);
        $to_status = pb2bTenderApplicationStatus::tryFrom($to);
        if ($from_status === null || $to_status === null) return false;
        if ($from_status === $to_status) return true;

        return match ($from_status) {
            pb2bTenderApplicationStatus::DRAFT => in_array($to_status, array(pb2bTenderApplicationStatus::SUBMITTED, pb2bTenderApplicationStatus::WITHDRAWN), true),
            pb2bTenderApplicationStatus::SUBMITTED => in_array($to_status, array(pb2bTenderApplicationStatus::WITHDRAWN, pb2bTenderApplicationStatus::ADMITTED, pb2bTenderApplicationStatus::REJECTED), true),
            pb2bTenderApplicationStatus::ADMITTED, pb2bTenderApplicationStatus::REJECTED => $to_status === pb2bTenderApplicationStatus::WITHDRAWN,
            pb2bTenderApplicationStatus::WITHDRAWN => false,
        };
    }

    public function transition(pb2bTenderApplication $application, string $status, array $data = array()): array
    {
        if (!pb2bTenderApplication::isAllowedStatus($status)
            || !self::isAllowedTransition($application->getStatusCode(), $status)) {
            return array('error' => true, 'message' => 'Переход между статусами заявки недоступен');
        }
        $data = array_replace($application->data, $data, array('status' => $status));
        return $application->save($data);
    }
}
