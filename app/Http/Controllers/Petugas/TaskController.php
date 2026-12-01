<?php

namespace App\Http\Controllers\Petugas;

use App\Http\Controllers\Controller;
use App\Http\Requests\Petugas\CompletePaRequest;
use App\Http\Requests\Petugas\KendalaPaRequest;
use App\Models\Evidence;
use App\Models\Officer;
use App\Services\RouteOrderingService;
use App\Models\FatPoint;
use App\Models\KendalaReason;
use App\Models\PaOrder;
use App\Models\Splitter;
use App\Services\AuditLogger;
use App\Support\PaginationOptions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TaskController extends Controller
{
    /**
     * FR-07: Halaman "Tugas Saya" -- daftar PA dan progres n/20.
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', PaOrder::class);

        $officerId = $request->user()->officer?->id;

        // Akun petugas yang belum tertaut ke baris `officers` -- tanpa guard
        // ini, where('current_officer_id', null) diam-diam berubah jadi
        // whereNull() oleh query builder dan malah menampilkan SEMUA PA yang
        // belum ditugaskan siapa pun ke akun ini.
        if (! $officerId) {
            return view('petugas.dashboard', [
                'tasks' => collect(),
                'progress' => 0,
                'target' => 0,
                'routeData' => [],
                'nextTask' => null,
                'nextTaskNavigationUrl' => null,
                'nextTaskWazeUrl' => null,
                'originLat' => null,
                'originLng' => null,
                'routeOrigin' => null,
                'routeOriginName' => null,
                'locationAccuracy' => null,
                'workRouteUrl' => null,
                'routeStopCount' => 0,
            ])->with('warning', 'Akun kamu belum terhubung ke data petugas manapun. Hubungi Admin.');
        }

        $tasks = PaOrder::query()
            ->where('current_officer_id', $officerId)
            ->where(function ($query) {
                $query->whereDate('assigned_date', now()->toDateString())
                    ->orWhereIn('current_status', [
                        PaOrder::STATUS_ASSIGNED,
                        PaOrder::STATUS_ON_PROGRESS,
                        PaOrder::QC_STATUS_REJECTED,
                    ]);
            })
            ->with(['region', 'currentOfficer.kantorPerwakilan'])
            ->orderBy('current_status')
            ->get();

        // Titik awal rute: lokasi petugas saat ini (query lat/lng dari
        // geolocation halaman) kalau ada; kalau tidak, fallback ke
        // koordinat kantor KP petugas itu; kalau KP juga tidak punya
        // koordinat, urutan tetap seperti semula.
        $officer = Officer::with('kantorPerwakilan')->find($officerId);
        $originLat = $this->normalizeCoordinate($request->query('lat'), -90, 90);
        $originLng = $this->normalizeCoordinate($request->query('lng'), -180, 180);
        $routeOrigin = null;
        $routeOriginName = null;

        if ($originLat !== null && $originLng !== null) {
            $routeOrigin = 'lokasi';
        } else {
            $kantor = $officer?->kantorPerwakilan;
            if ($kantor !== null && is_numeric($kantor->latitude) && is_numeric($kantor->longitude)) {
                $originLat = (float) $kantor->latitude;
                $originLng = (float) $kantor->longitude;
                $routeOrigin = 'kp';
                $routeOriginName = $kantor->nama;
            }
        }

        $routeTasks = $tasks->filter(fn (PaOrder $task) => $this->isRouteTask($task))->values();

        if ($originLat !== null && $originLng !== null) {
            $routeTasks = RouteOrderingService::orderByRoute(
                $routeTasks,
                $originLat,
                $originLng,
                fn (PaOrder $task) => $this->taskCoordinates($task)
            );
        }

        $routeData = $this->buildRouteData($routeTasks, $originLat, $originLng, $request->query('accuracy'), $routeOrigin);
        $tasks = $routeTasks->concat($tasks->reject(fn (PaOrder $task) => $this->isRouteTask($task)))->values();
        $nextTask = $routeTasks->first();
        $nextTaskNavigationUrl = $this->buildMapsDirectionUrl($nextTask, $originLat, $originLng);
        $nextTaskWazeUrl = $this->buildWazeDirectionUrl($nextTask, $originLat, $originLng);
        $workRouteUrl = $this->buildMapsRouteUrl($routeTasks, $originLat, $originLng);

        $doneStatuses = [
            PaOrder::STATUS_DONE,
            PaOrder::BLUEPRINT_STATUS_PENDING_QC,
            PaOrder::QC_STATUS_PASSED,
            PaOrder::BLUEPRINT_STATUS_BAST_ISSUED,
            PaOrder::BLUEPRINT_STATUS_PAID,
        ];
        $doneToday = $tasks->whereIn('current_status', $doneStatuses)->count();

        return view('petugas.dashboard', [
            'tasks' => $tasks,
            'progress' => $doneToday,
            'target' => $tasks->count(),
            'routeData' => $routeData,
            'nextTask' => $nextTask,
            'nextTaskNavigationUrl' => $nextTaskNavigationUrl,
            'nextTaskWazeUrl' => $nextTaskWazeUrl,
            'workRouteUrl' => $workRouteUrl,
            'routeStopCount' => $routeTasks->count(),
            'originLat' => $originLat,
            'originLng' => $originLng,
            'routeOrigin' => $routeOrigin,
            'routeOriginName' => $routeOriginName,
            'locationAccuracy' => $this->normalizeCoordinate($request->query('accuracy'), 0, 100000),
        ]);
    }

    private function isRouteTask(PaOrder $task): bool
    {
        return in_array($task->current_status, [
            PaOrder::STATUS_ASSIGNED,
            PaOrder::STATUS_ON_PROGRESS,
            PaOrder::QC_STATUS_REJECTED,
        ], true);
    }

    private function buildRouteData($tasks, ?float $originLat, ?float $originLng, mixed $accuracy = null, ?string $routeOrigin = null): array
    {
        if ($originLat === null || $originLng === null) {
            return [];
        }

        $routeData = [];

        foreach ($tasks as $index => $task) {
            $detailQuery = array_filter([
                'lat' => $originLat,
                'lng' => $originLng,
                'accuracy' => $this->normalizeCoordinate($accuracy, 0, 100000),
            ], fn ($value) => $value !== null);

            $routeData[$task->id] = [
                'order' => $index + 1,
                'distance' => $this->routeDistanceLabel($task, $routeOrigin),
                'detail_url' => route('petugas.tasks.show', $task)
                    . ($detailQuery === [] ? '' : '?' . http_build_query($detailQuery)),
            ];
        }

        return $routeData;
    }

    /**
     * Label jarak satu tugas di rute: jarak dari titik sebelumnya.
     * Tugas pertama diukur dari titik awal (lokasi petugas / KP),
     * tugas berikutnya dari tugas sebelumnya, tugas tanpa koordinat
     * tampil 'Tanpa koordinat'.
     */
    private function routeDistanceLabel(PaOrder $task, ?string $routeOrigin): string
    {
        $distanceKm = $task->jarak_km ?? null;

        if ($distanceKm === null) {
            return 'Tanpa koordinat';
        }

        $label = RouteOrderingService::formatDistance($distanceKm);

        if ($task->jarak_dari_awal ?? false) {
            return $label . ($routeOrigin === 'kp' ? ' dari KP' : ' dari lokasimu');
        }

        return $label . ' dari tugas sebelumnya';
    }

    private function taskCoordinates(PaOrder $task): ?array
    {
        if (is_numeric($task->latitude) && is_numeric($task->longitude)
            && (float) $task->latitude >= -90 && (float) $task->latitude <= 90
            && (float) $task->longitude >= -180 && (float) $task->longitude <= 180) {
            return ['lat' => (float) $task->latitude, 'lng' => (float) $task->longitude];
        }

        if ($task->kantorPerwakilan && is_numeric($task->kantorPerwakilan->latitude) && is_numeric($task->kantorPerwakilan->longitude)) {
            return ['lat' => (float) $task->kantorPerwakilan->latitude, 'lng' => (float) $task->kantorPerwakilan->longitude];
        }

        if ($task->currentOfficer && $task->currentOfficer->kantorPerwakilan && is_numeric($task->currentOfficer->kantorPerwakilan->latitude) && is_numeric($task->currentOfficer->kantorPerwakilan->longitude)) {
            return ['lat' => (float) $task->currentOfficer->kantorPerwakilan->latitude, 'lng' => (float) $task->currentOfficer->kantorPerwakilan->longitude];
        }

        return null;
    }

    private function normalizeCoordinate(mixed $value, float $minimum, float $maximum): ?float
    {
        if (! is_numeric($value)) {
            return null;
        }

        $float = (float) $value;

        if (! is_finite($float) || $float < $minimum || $float > $maximum) {
            return null;
        }

        return $float;
    }

    private function buildMapsDirectionUrl(?PaOrder $task, ?float $originLat, ?float $originLng): ?string
    {
        if ($task === null) {
            return null;
        }

        $coordinates = $this->taskCoordinates($task);

        if ($coordinates === null) {
            $destination = trim((string) ($task->address ?: $task->customer_name ?: $task->pa_number ?: 'lokasi PA'));

            if ($originLat !== null && $originLng !== null) {
                return 'https://www.google.com/maps/dir/?api=1&origin=' . $originLat . ',' . $originLng
                    . '&destination=' . urlencode($destination)
                    . '&travelmode=driving';
            }

            return 'https://www.google.com/maps/search/?api=1&query=' . urlencode($destination);
        }

        if ($originLat !== null && $originLng !== null) {
            return 'https://www.google.com/maps/dir/?api=1&origin=' . $originLat . ',' . $originLng
                . '&destination=' . $coordinates['lat'] . ',' . $coordinates['lng']
                . '&travelmode=driving';
        }

        return 'https://www.google.com/maps/search/?api=1&query=' . urlencode($coordinates['lat'] . ',' . $coordinates['lng']);
    }

    private function buildMapsRouteUrl($tasks, ?float $originLat, ?float $originLng): ?string
    {
        if ($tasks->isEmpty() || $originLat === null || $originLng === null) {
            return null;
        }

        $stops = $tasks->take(10)->values();
        $destination = $this->taskRoutePlace($stops->last());

        if ($destination === null) {
            return null;
        }

        $waypoints = $stops->slice(0, -1)
            ->map(fn (PaOrder $task) => $this->taskRoutePlace($task))
            ->filter()
            ->implode('|');
        $url = 'https://www.google.com/maps/dir/?api=1&origin=' . $originLat . ',' . $originLng
            . '&destination=' . urlencode($destination)
            . '&travelmode=driving';

        return $waypoints !== '' ? $url . '&waypoints=' . urlencode($waypoints) : $url;
    }

    private function taskRoutePlace(PaOrder $task): ?string
    {
        $coordinates = $this->taskCoordinates($task);

        if ($coordinates !== null) {
            return $coordinates['lat'] . ',' . $coordinates['lng'];
        }

        $address = trim((string) ($task->address ?: $task->customer_name ?: $task->pa_number));

        return $address !== '' ? $address : null;
    }

    private function buildWazeDirectionUrl(?PaOrder $task, ?float $originLat, ?float $originLng): ?string
    {
        if ($task === null) {
            return null;
        }

        $coordinates = $this->taskCoordinates($task);

        if ($coordinates === null) {
            $query = urlencode(trim((string) ($task->address ?: $task->customer_name ?: $task->pa_number ?: 'lokasi PA')));

            return 'https://www.waze.com/ul?q=' . $query;
        }

        return 'https://www.waze.com/ul?ll=' . $coordinates['lat'] . ',' . $coordinates['lng'] . '&navigate=yes';
    }

    public function show(Request $request, PaOrder $paOrder)
    {
        $this->authorize('view', $paOrder);
        $paOrder->load(['evidences', 'region']);

        $originLat = $this->normalizeCoordinate($request->query('lat'), -90, 90);
        $originLng = $this->normalizeCoordinate($request->query('lng'), -180, 180);
        $locationAccuracy = $this->normalizeCoordinate($request->query('accuracy'), 0, 100000);

        $tasks = PaOrder::query()
            ->where('current_officer_id', $request->user()->officer?->id)
            ->whereIn('current_status', [PaOrder::STATUS_ASSIGNED, PaOrder::STATUS_ON_PROGRESS, PaOrder::QC_STATUS_REJECTED])
            ->whereKeyNot($paOrder->id)
            ->with(['region', 'currentOfficer.kantorPerwakilan'])
            ->get();

        if ($originLat !== null && $originLng !== null) {
            $tasks = RouteOrderingService::orderByRoute(
                $tasks,
                $originLat,
                $originLng,
                fn (PaOrder $task) => $this->taskCoordinates($task)
            );
        }

        $nextTask = $tasks->first();
        $nextTaskQuery = http_build_query(array_filter([
                'lat' => $originLat,
                'lng' => $originLng,
                'accuracy' => $locationAccuracy,
            ], fn ($value) => $value !== null));
        $nextTaskDetailUrl = $nextTask
            ? route('petugas.tasks.show', $nextTask) . ($nextTaskQuery === '' ? '' : '?' . $nextTaskQuery)
            : null;
        $nextTaskNavigationUrl = $this->buildMapsDirectionUrl($nextTask, $originLat, $originLng);
        $nextTaskWazeUrl = $this->buildWazeDirectionUrl($nextTask, $originLat, $originLng);
        $currentTaskNavigationUrl = $this->buildMapsDirectionUrl($paOrder, $originLat, $originLng);
        $currentTaskWazeUrl = $this->buildWazeDirectionUrl($paOrder, $originLat, $originLng);

        $fatPoints = FatPoint::query()
            ->where('is_active', true)
            ->where('region_id', $paOrder->region_id)
            ->with(['splitters' => fn ($query) => $query->where('is_active', true)->orderBy('kode_splitter')])
            ->orderBy('kode_fat')
            ->get();

        return view('petugas.tugas.show', [
            'paOrder' => $paOrder,
            'kendalaReasons' => KendalaReason::active()->orderBy('label')->get(),
            'fatPoints' => $fatPoints,
            'nextTask' => $nextTask,
            'nextTaskDetailUrl' => $nextTaskDetailUrl,
            'nextTaskNavigationUrl' => $nextTaskNavigationUrl,
            'nextTaskWazeUrl' => $nextTaskWazeUrl,
            'currentTaskNavigationUrl' => $currentTaskNavigationUrl,
            'currentTaskWazeUrl' => $currentTaskWazeUrl,
            'currentTaskCoordinates' => $this->taskCoordinates($paOrder),
            'originLat' => $originLat,
            'originLng' => $originLng,
            'locationAccuracy' => $locationAccuracy,
        ]);
    }

    /**
     * FR-08: tombol "Mulai" -- UNASSIGNED tidak mungkin sampai sini karena
     * belum ada current_officer_id; transisi valid hanya ASSIGNED -> ON_PROGRESS.
     */
    public function start(PaOrder $paOrder)
    {
        $this->authorize('start', $paOrder);
        $fromStatus = $paOrder->current_status;

        $paOrder->update([
            'current_status' => PaOrder::STATUS_ON_PROGRESS,
            'started_at' => now(),
        ]);

        $paOrder->statusLogs()->create([
            'from_status' => $fromStatus,
            'to_status' => PaOrder::STATUS_ON_PROGRESS,
            'changed_by' => auth()->id(),
            'changed_at' => now(),
        ]);

        AuditLogger::log('task_started', 'PaOrder', $paOrder->id, "PA {$paOrder->pa_number} dimulai oleh petugas.");

        return back()->with('status', 'Pekerjaan dimulai.');
    }

    /** Simpan hanya langkah Close ICRM berikutnya setelah validasi server. */
    public function closeIcrm(Request $request, PaOrder $paOrder)
    {
        $this->authorize('complete', $paOrder);

        $validatedStep = $request->validate([
            'step_number' => ['required', 'integer', 'between:1,6'],
        ]);
        $stepNumber = (int) $validatedStep['step_number'];
        $savedStep = $this->savedCloseIcrmStep($paOrder);

        if ($stepNumber !== $savedStep + 1) {
            return back()->withErrors([
                'step_number' => 'Selesaikan checklist secara berurutan sebelum melanjutkan.',
            ])->withInput();
        }

        if ($stepNumber === 4 && blank($paOrder->id_pln)) {
            return back()->withErrors([
                'id_pln_confirmed' => 'ID PLN belum tersedia pada data PA. Hubungi Admin untuk memperbaiki data upload.',
            ])->withInput();
        }

        $image = ['required', 'image', 'max:4096'];
        $rules = match ($stepNumber) {
            1 => ['foto_k3_awal' => $image],
            2 => [
                'foto_ont_depan' => $image,
                'foto_ont_belakang_sn' => $image,
                'serial_number_ont' => ['nullable', 'string', 'max:120'],
            ],
            3 => [
                'kabel_panjang_meter' => ['required', 'numeric', 'min:0', 'max:999999.99'],
                'foto_fat_terdekat' => $image,
                'fat_point_id' => ['required', 'integer', Rule::exists('fat_points', 'id')->where('is_active', true)],
                'splitter_id' => ['required', 'integer', Rule::exists('splitters', 'id')->where('is_active', true)],
                'port_number' => ['required', 'integer', 'min:1'],
            ],
            4 => [
                'id_pln_confirmed' => ['required', 'accepted'],
                'kwh_status' => ['required', 'in:ADA,TIDAK_DITEMUKAN'],
                'foto_kwh_meter' => ['nullable', 'required_if:kwh_status,ADA', 'image', 'max:4096'],
                'kwh_note' => ['required', 'string', 'max:255'],
            ],
            5 => ['foto_k3_akhir' => $image],
            6 => [
                'ba_pengambilan_perangkat' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:8192'],
                'receiver_name' => ['required', 'string', 'max:150'],
            ],
        };

        $data = $request->validate($rules, [
            'required' => 'Bagian ini wajib diisi sebelum melanjutkan.',
            'accepted' => 'Konfirmasi harus dicentang sebelum melanjutkan.',
            'image' => 'Bukti harus berupa gambar.',
            'file' => 'BA Pengambilan harus berupa PDF atau gambar.',
            'max' => 'Ukuran file melebihi batas yang diizinkan.',
            'sn_ont_readable.in' => 'Pilih apakah SN pada foto terbaca dengan jelas.',
            'kwh_status.in' => 'Pilih status KWH Meter.',
            'port_number.min' => 'Port minimal adalah 1.',
        ]);

        if ($stepNumber === 3) {
            $fatPoint = FatPoint::query()
                ->whereKey($data['fat_point_id'])
                ->where('is_active', true)
                ->with(['splitters' => fn ($query) => $query
                    ->where('is_active', true)
                    ->with(['paOrders' => fn ($paQuery) => $paQuery
                        ->where('pa_orders.id', '!=', $paOrder->id)
                        ->select('pa_orders.id', 'pa_orders.splitter_id', 'pa_orders.port_number')])
                    ->orderBy('kode_splitter')])
                ->first();
            $splitter = Splitter::query()
                ->whereKey($data['splitter_id'])
                ->where('is_active', true)
                ->where('fat_point_id', $data['fat_point_id'])
                ->first();

            if (! $fatPoint || ! $splitter) {
                return back()->withErrors([
                    'splitter_id' => 'Pilih FAT dan splitter aktif yang sesuai dengan wilayah PA.',
                ])->withInput();
            }

            if ($data['port_number'] > $splitter->capacity_port) {
                return back()->withErrors([
                    'port_number' => "Port splitter ini hanya tersedia sampai nomor {$splitter->capacity_port}.",
                ])->withInput();
            }

            $portInUse = PaOrder::query()
                ->where('id', '!=', $paOrder->id)
                ->where('splitter_id', $splitter->id)
                ->where('port_number', $data['port_number'])
                ->exists();

            if ($portInUse) {
                return back()->withErrors([
                    'port_number' => 'Port yang dipilih sudah digunakan PA lain.',
                ])->withInput();
            }
        }

        foreach ($this->stepEvidence($stepNumber, $data) as $field => $type) {
            $this->storeEvidence($request, $paOrder, $field, $type);
        }

        $stepLabel = "STEP_{$stepNumber}";
        $attributes = ['close_icrm_step' => $stepLabel];

        if ($stepNumber === 2) {
            $attributes['serial_number_ont'] = filled($data['serial_number_ont'] ?? null)
                ? trim($data['serial_number_ont'])
                : null;
        } elseif ($stepNumber === 3) {
            $attributes['kabel_panjang_meter'] = $data['kabel_panjang_meter'];
            $attributes['fat_point_id'] = $data['fat_point_id'];
            $attributes['splitter_id'] = $data['splitter_id'];
            $attributes['port_number'] = $data['port_number'];
        } elseif ($stepNumber === 4) {
            $attributes['id_pln_confirmed'] = true;
            $attributes['kwh_status'] = $data['kwh_status'];
            $attributes['kwh_note'] = trim($data['kwh_note']);
        } elseif ($stepNumber === 6) {
            $attributes['current_status'] = PaOrder::BLUEPRINT_STATUS_PENDING_QC;
            $attributes['completed_at'] = now();
            $attributes['qc_status'] = PaOrder::QC_STATUS_PENDING;
        }

        $fromStatus = $paOrder->current_status;
        $paOrder->update($attributes);

        if ($stepNumber === 6) {
            $paOrder->statusLogs()->create([
                'from_status' => $fromStatus,
                'to_status' => PaOrder::BLUEPRINT_STATUS_PENDING_QC,
                'changed_by' => $request->user()->id,
                'note' => 'Checklist Close ICRM lengkap; dokumen BA Pengambilan telah diunggah dan menunggu QC.',
                'changed_at' => now(),
            ]);
        }

        AuditLogger::log(
            'close_icrm_step_saved',
            'PaOrder',
            $paOrder->id,
            "Langkah {$stepNumber} Close ICRM tersimpan untuk PA {$paOrder->pa_number}."
        );

        if ($stepNumber === 6) {
            return $this->redirectToTaskContinuation($request, $paOrder, "PA {$paOrder->pa_number} selesai dan masuk antrean QC.");
        }

        return redirect($this->routeWithLocationQuery($request, 'petugas.tasks.show', $paOrder))
            ->with('status', "Langkah {$stepNumber} tersimpan. Lanjutkan ke langkah " . ($stepNumber + 1) . '.');
    }

    public function complete(CompletePaRequest $request, PaOrder $paOrder)
    {
        $this->authorize('complete', $paOrder);
        if ($this->savedCloseIcrmStep($paOrder) !== 5) {
            return back()->withErrors([
                'close_icrm_step' => 'Selesaikan langkah 1 sampai 5 melalui wizard sebelum mengunggah BA Pengambilan.',
            ]);
        }

        $request->merge(['step_number' => 6]);

        return $this->closeIcrm($request, $paOrder);
    }

    private function savedCloseIcrmStep(PaOrder $paOrder): int
    {
        return (int) str_replace('STEP_', '', (string) $paOrder->close_icrm_step);
    }

    private function taskLocationQuery(Request $request): array
    {
        $lat = $this->normalizeCoordinate($request->input('lat'), -90, 90);
        $lng = $this->normalizeCoordinate($request->input('lng'), -180, 180);
        $accuracy = $this->normalizeCoordinate($request->input('accuracy'), 0, 100000);

        return array_filter([
            'lat' => $lat,
            'lng' => $lng,
            'accuracy' => $accuracy,
        ], fn ($value) => $value !== null);
    }

    private function routeWithLocationQuery(Request $request, string $routeName, mixed $routeParameters = null): string
    {
        $url = route($routeName, $routeParameters);
        $query = $this->taskLocationQuery($request);

        if ($query === []) {
            return $url;
        }

        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
    }

    private function redirectToTaskContinuation(Request $request, PaOrder $paOrder, string $statusMessage)
    {
        $lastStopCoordinates = $this->taskCoordinates($paOrder);
        $originLat = $lastStopCoordinates['lat'] ?? $this->normalizeCoordinate($request->input('lat'), -90, 90);
        $originLng = $lastStopCoordinates['lng'] ?? $this->normalizeCoordinate($request->input('lng'), -180, 180);

        $nextTask = PaOrder::query()
            ->where('current_officer_id', $request->user()->officer?->id)
            ->whereIn('current_status', [PaOrder::STATUS_ASSIGNED, PaOrder::STATUS_ON_PROGRESS, PaOrder::QC_STATUS_REJECTED])
            ->whereKeyNot($paOrder->id)
            ->with(['region', 'currentOfficer.kantorPerwakilan'])
            ->get();

        if ($originLat !== null && $originLng !== null) {
            $nextTask = RouteOrderingService::orderByRoute(
                $nextTask,
                $originLat,
                $originLng,
                fn (PaOrder $task) => $this->taskCoordinates($task)
            );
        }

        $locationRoute = $nextTask->first();
        $redirectRoute = $locationRoute !== null ? route('petugas.tasks.show', $locationRoute) : route('petugas.tasks.index');

        $query = $this->taskLocationQuery($request);
        if ($lastStopCoordinates !== null) {
            $query = [
                'lat' => $lastStopCoordinates['lat'],
                'lng' => $lastStopCoordinates['lng'],
            ];
        }
        if ($query !== []) {
            $redirectRoute .= (str_contains($redirectRoute, '?') ? '&' : '?') . http_build_query($query);
        }

        return redirect($redirectRoute)->with('status', $statusMessage);
    }

    /** @return array<string, string> */
    private function stepEvidence(int $stepNumber, array $data): array
    {
        return match ($stepNumber) {
            1 => ['foto_k3_awal' => 'k3_awal'],
            2 => [
                'foto_ont_depan' => 'ont_depan',
                'foto_ont_belakang_sn' => 'ont_belakang_sn',
            ],
            3 => ['foto_fat_terdekat' => 'fat_terdekat'],
            4 => ($data['kwh_status'] ?? null) === 'ADA' ? ['foto_kwh_meter' => 'kwh_meter'] : [],
            5 => ['foto_k3_akhir' => 'k3_akhir'],
            6 => ['ba_pengambilan_perangkat' => 'ba_pengambilan_perangkat'],
        };
    }

    private function storeEvidence(Request $request, PaOrder $paOrder, string $field, string $type): void
    {
        $path = $request->file($field)->store('evidence/' . $paOrder->pa_number, 'public');
        $evidence = [
            'type' => $type,
            'file_path' => $path,
            'uploaded_by' => $request->user()->id,
        ];

        if ($type === 'ba_pengambilan_perangkat') {
            $evidence['receiver_name'] = $request->input('receiver_name');
            $evidence['pickup_time'] = now();
        }

        $paOrder->evidences()->create($evidence);
    }

    /**
     * FR-09: tombol "Kendala" -- alasan terstruktur + keterangan wajib.
     */
    public function kendala(KendalaPaRequest $request, PaOrder $paOrder)
    {
        $this->authorize('reportKendala', $paOrder);

        $data = $request->validated();
        $fromStatus = $paOrder->current_status;

        if ($request->hasFile('foto_kendala')) {
            $path = $request->file('foto_kendala')->store('evidence/' . $paOrder->pa_number, 'public');

            $paOrder->evidences()->create([
                'type' => 'kendala',
                'file_path' => $path,
                'uploaded_by' => $request->user()->id,
            ]);
        }

        $paOrder->update([
            'current_status' => PaOrder::STATUS_KENDALA,
            'kendala_reason_id' => $data['kendala_reason_id'],
            'notes' => $data['notes'],
        ]);

        $paOrder->statusLogs()->create([
            'from_status' => $fromStatus,
            'to_status' => PaOrder::STATUS_KENDALA,
            'changed_by' => $request->user()->id,
            'kendala_reason_id' => $data['kendala_reason_id'],
            'note' => $data['notes'],
            'changed_at' => now(),
        ]);

        AuditLogger::log(
            'task_kendala_reported',
            'PaOrder',
            $paOrder->id,
            "PA {$paOrder->pa_number} dilaporkan kendala: {$data['notes']}"
        );

        return $this->redirectToTaskContinuation($request, $paOrder, "PA {$paOrder->pa_number} dilaporkan kendala.");
    }

    public function report(Request $request)
    {
        $this->authorize('viewAny', PaOrder::class);

        $officerId = $request->user()->officer?->id;

        if (! $officerId) {
            return view('petugas.laporan.index', [
                'summary' => [
                    'total_tasks' => 0,
                    'completed_tasks' => 0,
                    'pending_qc' => 0,
                    'kendala_tasks' => 0,
                    'completion_rate' => 0,
                    'document_compliance' => 0,
                    'k3_compliance' => 0,
                ],
                'tasks' => collect(),
            ])->with('warning', 'Akun kamu belum terhubung ke data petugas manapun. Hubungi Admin.');
        }

        $tasks = PaOrder::query()
            ->where('current_officer_id', $officerId)
            ->whereDate('assigned_date', now()->toDateString())
            ->with(['region', 'evidences'])
            ->orderBy('current_status')
            ->get();

        $completedStatuses = [
            PaOrder::STATUS_DONE,
            PaOrder::BLUEPRINT_STATUS_PENDING_QC,
            PaOrder::QC_STATUS_PASSED,
            PaOrder::BLUEPRINT_STATUS_BAST_ISSUED,
            PaOrder::BLUEPRINT_STATUS_PAID,
        ];

        $completedTasks = $tasks->filter(fn (PaOrder $task) => in_array($task->current_status, $completedStatuses, true))->count();
        $pendingQc = $tasks->filter(fn (PaOrder $task) => $task->current_status === PaOrder::BLUEPRINT_STATUS_PENDING_QC || $task->qc_status === PaOrder::QC_STATUS_PENDING)->count();
        $kendalaTasks = $tasks->filter(fn (PaOrder $task) => $task->current_status === PaOrder::STATUS_KENDALA)->count();
        $documentCompliance = $tasks->isEmpty() ? 0 : (int) round(
            $tasks->filter(function (PaOrder $task) {
                $requiredEvidence = ['k3_awal', 'ont_depan', 'ont_belakang_sn', 'k3_akhir', 'ba_pengambilan_perangkat'];
                $types = $task->evidences->pluck('type')->all();

                return count(array_intersect($requiredEvidence, $types)) >= 4;
            })->count() / $tasks->count() * 100
        );
        $k3Compliance = $tasks->isEmpty() ? 0 : (int) round(
            $tasks->filter(function (PaOrder $task) {
                return filled($task->close_icrm_step) && (int) str_replace('STEP_', '', (string) $task->close_icrm_step) >= 5;
            })->count() / $tasks->count() * 100
        );

        $summary = [
            'total_tasks' => $tasks->count(),
            'completed_tasks' => $completedTasks,
            'pending_qc' => $pendingQc,
            'kendala_tasks' => $kendalaTasks,
            'completion_rate' => $tasks->isEmpty() ? 0 : (int) round(($completedTasks / $tasks->count()) * 100),
            'document_compliance' => $documentCompliance,
            'k3_compliance' => $k3Compliance,
        ];

        return view('petugas.laporan.index', [
            'summary' => $summary,
            'tasks' => $tasks,
        ]);
    }

    /**
     * Riwayat pekerjaan (Phase 2, disebut di Blueprint struktur menu 8.2).
     */
    public function history(Request $request)
    {
        $this->authorize('viewAny', PaOrder::class);
        $perPage = PaginationOptions::resolve($request->query('per_page'), 25);

        $officerId = $request->user()->officer?->id;

        if (! $officerId) {
            return view('petugas.riwayat.index', [
                'history' => collect(),
                'perPage' => $perPage,
            ])->with('warning', 'Akun kamu belum terhubung ke data petugas manapun. Hubungi Admin.');
        }

        $history = PaOrder::where('current_officer_id', $officerId)
            ->whereIn('current_status', [
                PaOrder::STATUS_DONE,
                PaOrder::STATUS_KENDALA,
                PaOrder::BLUEPRINT_STATUS_PENDING_QC,
                PaOrder::QC_STATUS_PASSED,
                PaOrder::QC_STATUS_REJECTED,
                PaOrder::BLUEPRINT_STATUS_BAST_ISSUED,
                PaOrder::BLUEPRINT_STATUS_PAID,
            ])
            ->orderByDesc('completed_at')
            ->paginate($perPage)
            ->withQueryString();

        return view('petugas.riwayat.index', compact('history', 'perPage'));
    }

    public function profile(Request $request)
    {
        $user = $request->user();
        $officer = $user->officer()->with(['region', 'kantorPerwakilan'])->first();

        return view('petugas.profile.index', compact('user', 'officer'));
    }
}
