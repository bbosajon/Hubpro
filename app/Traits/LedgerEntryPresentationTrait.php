<?php

namespace App\Traits;

use App\Enums\LedgerAccount;
use App\Enums\LedgerTag;

trait LedgerEntryPresentationTrait
{
    private const COST_ACCOUNT_TYPE = 'expense';

    protected function partyIdsByType(array $linesByJournal): array
    {
        $ids = [LedgerAccount::PARTY_CUSTOMER => [], LedgerAccount::PARTY_SELLER => [], LedgerAccount::PARTY_DELIVERY_MAN => []];

        foreach ($linesByJournal as $lines) {
            foreach ($lines as $line) {
                if ($line->party_type !== null && isset($ids[$line->party_type]) && is_numeric($line->party_id)) {
                    $ids[$line->party_type][(string) $line->party_id] = (int) $line->party_id;
                }
            }
        }

        return array_map('array_values', $ids);
    }

    protected function partyLabel(?string $partyType, ?string $partyId, array $partyNames): string
    {
        $name = $partyNames[$partyType][(string) $partyId] ?? null;

        return match ($partyType) {
            LedgerAccount::PARTY_CUSTOMER => translate('Customer').' · '.($name ?: (str_starts_with((string) $partyId, 'guest') ? translate('Guest customer') : '#'.$partyId)),
            LedgerAccount::PARTY_SELLER => translate('Vendor').' · '.($name ?: '#'.$partyId),
            LedgerAccount::PARTY_DELIVERY_MAN => translate('Deliveryman').' · '.($name ?: '#'.$partyId),
            default => translate('Platform'),
        };
    }

    protected function journalEffects(array $lines, array $partyNames): array
    {
        $groups = [];

        foreach ($lines as $line) {
            $key = ($line->party_type ?? 'platform').':'.($line->party_id ?? '').':'.$line->account_code;
            $effect = LedgerAccount::balanceEffect(accountType: $line->account_type, debit: (float) $line->debit, credit: (float) $line->credit);

            $groups[$key] ??= ['party_type' => $line->party_type, 'party_id' => $line->party_id, 'account_code' => $line->account_code, 'is_cost' => $line->account_type === self::COST_ACCOUNT_TYPE, 'amount' => 0.0, 'tags' => []];
            $groups[$key]['amount'] += $effect;
            $groups[$key]['tags'][$line->tag] = ($groups[$key]['tags'][$line->tag] ?? 0.0) + $effect;
        }

        uasort($groups, fn (array $first, array $second): int => ($first['party_type'] === null) <=> ($second['party_type'] === null));

        return array_values(array_map(fn (array $group): array => [
            'party' => $this->partyLabel(partyType: $group['party_type'], partyId: $group['party_id'], partyNames: $partyNames),
            'balance' => LedgerAccount::label($group['account_code']),
            'amount' => $this->signedMoney(amount: $group['amount']),
            'tone' => ($group['amount'] < 0) !== $group['is_cost'] ? 'bad' : 'good',
            'breakdown' => count($group['tags']) > 1
                ? implode(', ', array_map(fn (string $tag, float $amount): string => LedgerTag::label($tag).' '.$this->signedMoney(amount: $amount), array_keys($group['tags']), $group['tags']))
                : null,
        ], array_filter($groups, fn (array $group): bool => abs($group['amount']) > 0.000001)));
    }

    protected function journalEntries(array $lines, array $partyNames): array
    {
        return array_map(fn (object $line): array => [
            'party' => $this->partyLabel(partyType: $line->party_type, partyId: $line->party_id, partyNames: $partyNames),
            'account' => $line->account_code.' '.LedgerAccount::label($line->account_code),
            'tag' => LedgerTag::label($line->tag),
            'debit' => (float) $line->debit > 0 ? $this->fullMoney(usdAmount: (float) $line->debit) : '',
            'credit' => (float) $line->credit > 0 ? $this->fullMoney(usdAmount: (float) $line->credit) : '',
        ], $lines);
    }

    protected function effectsText(array $effects): string
    {
        return implode('; ', array_map(fn (array $effect): string => $effect['party'].' · '.$effect['balance'].' '.$effect['amount'], $effects));
    }

    protected function entriesText(array $entries): string
    {
        return implode('; ', array_map(fn (array $entry): string => ($entry['debit'] !== '' ? translate('Debit') : translate('Credit')).' '.$entry['account'].' · '.$entry['party'].' '.($entry['debit'] !== '' ? $entry['debit'] : $entry['credit']), $entries));
    }

    protected function signedMoney(float $amount): string
    {
        return ($amount < 0 ? '−' : '+').$this->fullMoney(usdAmount: abs($amount));
    }
}
