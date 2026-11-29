<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\GenerateAssignmentRequest;
use App\Models\Assignment;
use App\Models\KantorPerwakilan;
use App\Models\Officer;
use App\Models\PaOrder;
use App\Models\Region;
use App\Services\WhatsappReminderService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class AssignmentController extends Controller
{
    public function index(Request $request)
    {
        $this->authorize('generateAssignment');

        $kantorPerwakilan = KantorPerwakilan::orderBy('nama')->get();
        $selectedKantorPerwakilan = $request->filled('kantor_perwakilan_id')
            ? $kantorPerwakilan->firstWhere('id', $request->integer('kantor_perwakilan_id'))
            : null;
        $target = max(1, min($request->integer('target_per_officer') ?: 20, 100));
        $officers = collect();
        $batch = session('assignment_batch');

        if ($selectedKantorPerwakilan) {
            $regionIds = $selectedKantorPerwakilan->regions()->pluck('regions.id')->all();
            $officers = Officer::query()
                ->where('is_active', true)
                ->where(function ($query) use ($selectedKantorPerwakilan, $regionIds) {
                    $query->where('kantor_perwakilan_id', $selectedKantorPerwakilan->id);
                    if ($regionIds !== []) {
                        $query->orWhereIn('region_id', $regionIds);
                    }
                })
                ->withCount(['currentPaOrders as carry_over_count' => fn ($query) => $query
                    ->whereIn('current_status', [PaOrder::STATUS_ASSIGNED, PaOrder::STATUS_ON_PROGRESS])])
                ->orderBy('name')
                ->get();
        }

        $batchPas = collect();
        if ($batch && $selectedKantorPerwakilan && (int) $batch['kantor_perwakilan_id'] === $selectedKantorPerwakilan->id) {
            $batchPas = PaOrder::with('region')
                ->whereIn('id', $batch['pa_ids'])
                ->orderBy('pa_number')
                ->get();
        }

        return view('admin.assignment.index', compact(
            'kantorPerwakilan', 'selectedKantorPerwakilan', 'target', 'officers', 'batch', 'batchPas'
        ));
    }

    /**
     * Template Excel batch PA (kolom pertama wajib: NO PA).
     * Admin tinggal isi, lalu upload di halaman Auto-Assignment.
     */
    public function template()
    {
        $this->authorize('generateAssignment');

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Batch PA');
        $sheet->fromArray([['NO PA', 'ID PELANGGAN', 'CATATAN']], null, 'A1');
        $sheet->getStyle('1:1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
        foreach (['A', 'B', 'C'] as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }

        $petunjuk = $spreadsheet->createSheet();
        $petunjuk->setTitle('Petunjuk');
        $petunjuk->fromArray([
            ['Cara pakai template ini'],
            ['1. Isi kolom NO PA dengan nomor PA yang mau dibagikan ke petugas.'],
            ['2. Kolom ID PELANGGAN dan CATATAN boleh dikosongkan.'],
            ['3. Satu baris = satu PA.'],
            ['4. Upload file ini di halaman Auto-Assignment, pilih KP, lalu pilih petugas.'],
            ['5. Hanya PA berstatus UNASSIGNED di KP yang dipilih yang bisa dibagikan.'],
            ['6. PA yang tidak ditemukan, sudah ditugaskan, atau di luar KP akan dilewati dan dilaporkan.'],
        ], null, 'A1');
        $petunjuk->getColumnDimension('A')->setAutoSize(true);

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 'template-batch-pa.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * Langkah 1 alur baru: upload file Excel batch PA + pilih KP.
     * File dibaca, nomor PA dicocokkan ke Master Data PA, hasilnya
     * disimpan di session untuk langkah generate.
     */
    public function batchPreview(Request $request)
    {
        $this->authorize('generateAssignment');

        $data = $request->validate([
            'kantor_perwakilan_id' => ['required', 'exists:kantor_perwakilan,id'],
            'pa_file' => ['required', 'file', 'extensions:xlsx,xls,csv', 'max:2048'],
        ]);

        $office = KantorPerwakilan::findOrFail($data['kantor_perwakilan_id']);

        try {
            $paNumbers = $this->readPaNumbersFromFile($request->file('pa_file'));
        } catch (\Throwable) {
            return back()->withErrors([
                'pa_file' => 'File tidak bisa dibaca sebagai Excel/CSV. Pakai template Excel yang sudah disediakan.',
            ]);
        }

        if ($paNumbers === []) {
            return back()->withErrors([
                'pa_file' => 'File tidak berisi nomor PA. Pakai template Excel (kolom pertama: NO PA).',
            ]);
        }

        $regionIds = $office->regions()->pluck('regions.id')->all();
        $lookupNumbers = array_values(array_unique(array_merge(
            $paNumbers,
            array_map(fn ($number) => mb_strtoupper($number), $paNumbers)
        )));
        $orders = PaOrder::with('region')
            ->whereIn('pa_number', $lookupNumbers)
            ->get()
            ->keyBy(fn (PaOrder $pa) => mb_strtoupper(trim($pa->pa_number)));

        $paIds = [];
        $skipped = [];
        $seen = [];
        foreach ($paNumbers as $number) {
            $key = mb_strtoupper(trim($number));

            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $pa = $orders->get($key);

            if (! $pa) {
                $skipped[] = ['pa_number' => $number, 'alasan' => 'Tidak ditemukan di Master Data PA'];
                continue;
            }

            $inScope = (int) $pa->kantor_perwakilan_id === $office->id
                || in_array($pa->region_id, $regionIds, true);

            if (! $inScope) {
                $skipped[] = ['pa_number' => $number, 'alasan' => 'Di luar wilayah ' . $office->nama];
                continue;
            }

            if ($pa->current_status !== PaOrder::STATUS_UNASSIGNED) {
                $skipped[] = ['pa_number' => $number, 'alasan' => 'Sudah ' . $pa->current_status];
                continue;
            }

            $paIds[] = $pa->id;
        }

        session(['assignment_batch' => [
            'kantor_perwakilan_id' => $office->id,
            'pa_ids' => $paIds,
            'skipped' => $skipped,
        ]]);

        return redirect()
            ->route('admin.assignments.index', ['kantor_perwakilan_id' => $office->id])
            ->with('status', count($paIds) . ' PA siap dibagikan, ' . count($skipped) . ' dilewati. Pilih petugas lalu Generate Tugas.');
    }

    /**
     * Langkah 2 alur baru: bagikan PA dari file batch ke petugas
     * yang dipilih, round-robin dengan kuota target per petugas
     * (target dikurangi pekerjaan yang masih berjalan).
     */
    public function generate(GenerateAssignmentRequest $request)
    {
        $data = $request->validated();
        $target = $request->targetPerOfficer();
        $office = KantorPerwakilan::findOrFail($data['kantor_perwakilan_id']);
        $batch = session('assignment_batch');

        if (! $batch || (int) ($batch['kantor_perwakilan_id'] ?? 0) !== $office->id || empty($batch['pa_ids'])) {
            return back()->withErrors([
                'pa_file' => 'Batch PA belum di-upload atau sudah kedaluwarsa. Upload ulang file Excel batch-nya.',
            ]);
        }

        $regionIds = $office->regions()->pluck('regions.id')->all();
        $officers = Officer::query()
            ->whereIn('id', $data['officer_ids'])
            ->where('is_active', true)
            ->where(function ($query) use ($office, $regionIds) {
                $query->where('kantor_perwakilan_id', $office->id);
                if ($regionIds !== []) {
                    $query->orWhereIn('region_id', $regionIds);
                }
            })
            ->orderBy('name')
            ->get();

        if ($officers->isEmpty()) {
            return back()->withErrors([
                'officer_ids' => 'Tidak ada petugas aktif yang dipilih di ' . $office->nama . '.',
            ]);
        }

        $result = DB::transaction(fn () => $this->runBatchGenerate($officers, $batch['pa_ids'], $target));
        session()->forget('assignment_batch');

        $message = "{$result['assigned']} PA berhasil dibagikan ke {$result['officers_count']} petugas di {$office->nama}.";

        if ($result['skipped'] > 0) {
            $message .= " {$result['skipped']} PA dilewati (kuota petugas habis atau PA sudah tidak UNASSIGNED saat diproses).";
        }

        return back()->with('status', $message);
    }

    private function runBatchGenerate(Collection $officers, array $paIds, int $target): array
    {
        $carryOverCounts = PaOrder::whereIn('current_officer_id', $officers->pluck('id'))
            ->whereIn('current_status', [PaOrder::STATUS_ASSIGNED, PaOrder::STATUS_ON_PROGRESS])
            ->selectRaw('current_officer_id, COUNT(*) as total')
            ->groupBy('current_officer_id')
            ->pluck('total', 'current_officer_id');

        $quotas = [];
        foreach ($officers as $officer) {
            $carryOver = (int) ($carryOverCounts[$officer->id] ?? 0);
            $quotas[$officer->id] = max($target - $carryOver, 0);
        }

        $candidates = PaOrder::query()
            ->whereIn('id', $paIds)
            ->where('current_status', PaOrder::STATUS_UNASSIGNED)
            ->orderBy('pa_number')
            ->get();

        $totalAssigned = 0;
        $officerIds = $officers->pluck('id')->values();
        $officerIndex = 0;

        foreach ($candidates as $pa) {
            $tries = 0;

            while ($tries < $officerIds->count()) {
                $officerId = $officerIds[$officerIndex % $officerIds->count()];
                $officerIndex++;
                $tries++;

                if ($quotas[$officerId] > 0) {
                    $this->assignOnePa($pa, $officerId);
                    $quotas[$officerId]--;
                    $totalAssigned++;
                    break;
                }
            }
        }

        return [
            'assigned' => $totalAssigned,
            'officers_count' => $officers->count(),
            'skipped' => count($paIds) - $totalAssigned,
        ];
    }

    private function readPaNumbersFromFile(UploadedFile $file): array
    {
        $spreadsheet = IOFactory::load($file->getRealPath());
        $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);

        $numbers = [];
        foreach ($rows as $row) {
            $value = trim((string) ($row[0] ?? ''));

            if ($value === '') {
                continue;
            }

            $lower = mb_strtolower($value);

            if (in_array($lower, ['no pa', 'no. pa', 'pa_number', 'pa number'], true)) {
                continue;
            }

            $numbers[] = $value;
        }

        return $numbers;
    }

    private function assignOnePa(PaOrder $pa, int $officerId): void
    {
        // Simpan ke assignments, ubah status, catat status_logs
        $pa->update([
            'current_status' => PaOrder::STATUS_ASSIGNED,
            'current_officer_id' => $officerId,
            'assigned_date' => now()->toDateString(),
        ]);

        Assignment::create([
            'pa_id' => $pa->id,
            'officer_id' => $officerId,
            'assign_date' => now()->toDateString(),
            'assigned_by' => auth()->id(),
            'source' => 'manual',
        ]);

        $pa->statusLogs()->create([
            'from_status' => PaOrder::STATUS_UNASSIGNED,
            'to_status' => PaOrder::STATUS_ASSIGNED,
            'changed_by' => auth()->id(),
            'changed_at' => now(),
        ]);

        $officer = Officer::with('region')->find($officerId);
        if ($officer) {
            $message = app(WhatsappReminderService::class)->buildDefaultMessage(
                $officer,
                $officer->region?->kabupaten_kota,
                max(1, (int) ($officer->daily_target ?? 20))
            );

            app(WhatsappReminderService::class)->send(
                $officer,
                $message,
                $officer->region?->kabupaten_kota,
                max(1, (int) ($officer->daily_target ?? 20))
            );
        }
    }

    /**
     * FR-06: ubah assignment manual (pindah petugas / lepas dari petugas).
     */
    public function remind(Request $request, Officer $officer, WhatsappReminderService $whatsappReminderService)
    {
        $this->authorize('generateAssignment');

        $office = $request->filled('kantor_perwakilan_id')
            ? KantorPerwakilan::find($request->integer('kantor_perwakilan_id'))
            : $officer->kantorPerwakilan;
        $region = $request->filled('region_id')
            ? Region::findOrFail($request->integer('region_id'))
            : $officer->region;

        $target = max(0, (int) $request->input('target_per_officer', $officer->daily_target ?? 20));
        $areaName = $office?->nama ?? $region?->kabupaten_kota;
        $message = $whatsappReminderService->buildDefaultMessage($officer, $areaName, $target);
        $waUrl = $whatsappReminderService->send($officer, $message, $areaName, $target);

        if ($waUrl) {
            return redirect()->back()->with('status', 'Reminder WhatsApp dikirim ke ' . $officer->name . '.');
        }

        return redirect()->back()->with('error', 'Nomor WhatsApp petugas belum tersedia untuk dikirim reminder.');
    }

    public function reassign(Request $request, Assignment $assignment)
    {
        $this->authorize('update', $assignment);

        $data = $request->validate([
            'officer_id' => ['nullable', 'exists:officers,id'],
        ]);

        $oldOfficerId = $assignment->officer_id;
        $paOrder = $assignment->paOrder;

        if (blank($data['officer_id']) && $paOrder->current_status !== PaOrder::STATUS_ASSIGNED) {
            return back()->withErrors([
                'assignment' => 'Hanya tugas yang belum dimulai yang dapat ditarik kembali.',
            ]);
        }

        if (blank($data['officer_id'])) {
            $paOrder->update([
                'current_officer_id' => null,
                'current_status' => PaOrder::STATUS_UNASSIGNED,
                'assigned_date' => null,
            ]);
            $assignment->update(['released_at' => now()]);
            $paOrder->statusLogs()->create([
                'from_status' => PaOrder::STATUS_ASSIGNED,
                'to_status' => PaOrder::STATUS_UNASSIGNED,
                'changed_by' => auth()->id(),
                'note' => 'Assignment ditarik kembali oleh Admin.',
                'changed_at' => now(),
            ]);
        } else {
            $paOrder->update(['current_officer_id' => $data['officer_id']]);
            $assignment->update(['officer_id' => $data['officer_id']]);
        }

        // FR-06 wajib tercatat -- reassignment tidak mengubah current_status
        // jadi PaOrderObserver TIDAK otomatis menangkap perubahan ini.
        \App\Services\AuditLogger::log(
            action: 'reassign_manual',
            entity: 'PaOrder',
            entityId: $paOrder->id,
            detail: "Petugas #{$oldOfficerId} \u2192 #".($data['officer_id'] ?? 'NULL')." (assignment #{$assignment->id})"
        );

        return back()->with('status', 'Assignment berhasil diubah.');
    }
}
