<?php

enum pb2bTenderParticipationStep: string
{
    case CRITERIA = 'criteria';
    case APPROVAL = 'approval';
    case QUALIFICATION = 'qualification';
    case PROPOSAL = 'proposal';

    public function name(): string
    {
        return match ($this) {
            self::CRITERIA => 'Заполнить все неценовые критерии',
            self::APPROVAL => 'Получить одобрение покупателя',
            self::QUALIFICATION => 'Пройти предварительную квалификацию',
            self::PROPOSAL => 'Подать предложение',
        };
    }
}
