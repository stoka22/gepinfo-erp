<?php

namespace App\Filament\Resources\TimeEntryResource\Pages;

use App\Enums\TimeEntryStatus;
use App\Enums\TimeEntryType;
use App\Filament\Resources\TimeEntryResource;
use App\Models\Employee;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditTimeEntry extends EditRecord
{
    protected static string $resource = TimeEntryResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        // employee alapján biztos company_id (ld. CreateTimeEntry ugyanezen logikája).
        if (! empty($data['employee_id'])) {
            $employeeCompanyId = Employee::withoutGlobalScopes()
                ->whereKey($data['employee_id'])
                ->value('company_id');

            if ($employeeCompanyId) {
                $data['company_id'] = $employeeCompanyId;
            }
        }

        if (($data['type'] ?? null) === TimeEntryType::Presence->value) {
            // A jelenlét-bejegyzés státusza MINDIG a be-/kilépés adataiból vezetődik le, nem
            // hagyatkozunk arra, hogy a mentett érték (esetleg egy örökölt, hibás "pending")
            // helyes — enélkül egy hibás státuszú bejegyzésen a be-/kilépés javítása sosem
            // futtatná le a munkaidő/túlóra újraszámolását (ld. TimeEntryObserver::settlePresence,
            // ami KIZÁRÓLAG checked_out státuszon fut).
            $data['status'] = filled($data['end_time'] ?? null)
                ? TimeEntryStatus::CheckedOut->value
                : TimeEntryStatus::CheckedIn->value;

            // Az "end_date" mező látható/szerkeszthető Jelenlétnél is (a ritka, ténylegesen
            // másnapra átnyúló esetre, pl. éjszakás műszak vagy pótolt hiányzó kilépés) --
            // ide csak egy tartalék kerül, ha valamiért mégis üresen érkezne a kilépési idő
            // mellett, az admin kifejezett választását sosem írjuk felül.
            if (filled($data['end_time'] ?? null) && empty($data['end_date'])) {
                $data['end_date'] = $data['start_date'] ?? null;
            } elseif (empty($data['end_time'] ?? null)) {
                $data['end_date'] = null;
            }

            // Ha az admin ténylegesen megváltoztatta a belépés idejét, a raw_start_time (az
            // importból örökölt, nyers idő) elavulttá válik — a lista "Kezdet" oszlopa, a
            // jelenléti ív és a túlóra-számítás is MINDIG a raw_start_time-ot részesíti
            // előnyben a start_time-mal szemben (ld. TimeEntryTable, AttendanceSheetService,
            // OvertimeBalanceService — mind `raw_start_time ?? start_time` mintát használnak),
            // enélkül egy admin által javított start_time sosem látszana/számítana be sehol —
            // a mentett javítás láthatatlan maradna, végtelen "újbóli javítás" érzetét keltve.
            $newStart = filled($data['start_time'] ?? null) ? substr($data['start_time'], 0, 5) : null;
            $oldStart = $this->record->start_time?->format('H:i');
            if ($newStart !== $oldStart) {
                $data['raw_start_time'] = null;
            }
        } else {
            if (in_array($data['status'] ?? null, [
                TimeEntryStatus::CheckedIn->value,
                TimeEntryStatus::CheckedOut->value,
            ], true)) {
                $data['status'] = TimeEntryStatus::Pending->value;
            }

            $data['start_time'] = null;
            $data['end_time'] = null;

            if (($data['type'] ?? null) !== TimeEntryType::Overtime->value) {
                $data['hours'] = null;
            }
        }

        return $data;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }

    // Felülvizsgálandó bejegyzésnél a Mentés könnyen véletlenül, átgondolás nélkül
    // kattintható -- ilyenkor kérjünk rá megerősítést.
    protected function getSaveFormAction(): Actions\Action
    {
        return parent::getSaveFormAction()
            ->requiresConfirmation(fn () => (bool) $this->record->needs_review)
            ->modalHeading('Felülvizsgálandó bejegyzés mentése')
            ->modalDescription('Ez a bejegyzés felülvizsgálatra van jelölve. Biztosan mented a módosításokat?')
            ->modalSubmitActionLabel('Mentés');
    }

    protected function getRedirectUrl(): string
    {
        // A Filament EditRecord::mount() már eltárolja a $this->previousUrl-t (a böngésző
        // Referer fejlécéből, a "Mégse" gomb ezt használja) -- csak akkor bízunk benne, ha
        // ténylegesen a lista oldaláról érkeztünk (a szűrők/lapszám a query stringjében
        // utaznak), különben (pl. közvetlen link megnyitásakor) a sima index URL a visszaesés.
        // Enélkül a mentés MINDIG a szűrő/lapszám nélküli index URL-re dobott vissza,
        // elveszítve, hol tartott az admin a listában.
        $indexUrl = static::getResource()::getUrl('index');
        if ($this->previousUrl && str_starts_with($this->previousUrl, $indexUrl)) {
            return $this->previousUrl;
        }

        return $indexUrl;
    }
}
