<?php

namespace App\Modules\Records\Http\Resources;

use App\Modules\Employees\Models\Employee;
use App\Modules\Identity\Support\DataAccess;
use App\Modules\Records\Enums\RecordType;
use App\Modules\Records\Support\RecordPage;
use App\Modules\Records\Support\RecordSummary;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * «تقرير الحالة الوظيفية»'s year from the records (D-044) and its latest records, for one employee.
 *
 * @mixin Employee
 */
class RecordSummaryResource extends JsonResource
{
    public function __construct(Employee $employee, private readonly int $year)
    {
        parent::__construct($employee);
    }

    public function toArray(Request $request): array
    {
        $s = RecordSummary::of($this->id, $this->year);
        $latest = RecordSummary::latest($this->id);
        $records = function (RecordType $type, $models) use ($request) {
            $models = collect($models)->each->setRelation('employee', $this->resource);
            RecordPage::prepare($type, $models);

            return RecordResource::collection($models)->resolve($request);
        };

        // A register the user cannot see gives nothing here (D-058): its parts are null.
        $access = DataAccess::current();
        $movements = $access->seesRegister(RecordType::Movements);
        $attendance = $access->seesRegister(RecordType::Attendance);
        $conduct = $access->seesRegister(RecordType::Conduct);

        return [
            'year' => $s['year'],
            'leaves' => $movements ? $s['leaves'] : null,
            'courses' => $movements ? $s['courses'] : null,
            'rewards_total' => $movements ? $s['rewards_total'] : null,
            'deductions_total' => $movements ? $s['deductions_total'] : null,
            'attendance' => $attendance ? $s['attendance'] : null,
            'conduct' => $conduct ? $s['conduct'] : null,
            'debts' => $access->seesRegister(RecordType::Debts) ? $s['debts'] : null,
            /** @var list<RecordResource>|null the last ten, newest first */
            'latest_movements' => $movements ? $records(RecordType::Movements, $latest['movements']) : null,
            /** @var list<RecordResource>|null the last five */
            'latest_conduct' => $conduct ? $records(RecordType::Conduct, $latest['conduct']) : null,
            /** @var RecordResource|null the last month */
            'latest_attendance' => $attendance && $latest['attendance'] !== null ? $records(RecordType::Attendance, [$latest['attendance']])[0] : null,
        ];
    }
}
