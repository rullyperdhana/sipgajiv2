<?php

namespace App\Http\Controllers\Api;

use App\Exports\EmployeesExport;
use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\EmployeeDocument;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;

class EmployeeController extends Controller
{
    /**
     * List pegawai dengan filter dan pagination
     */
    public function index(Request $request)
    {
        $query = DB::table('master_pegawai as m')
            ->leftJoin('skpd as s', 'm.kdskpd', '=', DB::raw('s.kode_skpd COLLATE utf8mb4_unicode_ci'))
            ->select('m.id', 'm.nip', 'm.nama', 'm.kdskpd', 'm.kdjenkel', 'm.kd_jns_peg', 'm.kdstapeg', 'm.kdfungsi', 's.nama_skpd');

        $user = $request->user();
        if ($user && !$user->isSuperAdmin()) {
            $query->whereIn('m.kdskpd', $user->getAccessibleSkpdCodes());
        } elseif ($request->filled('skpd_id')) {
            $query->where('m.kdskpd', $request->skpd_id);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('m.nama', 'like', "%{$search}%")
                    ->orWhere('m.nip', 'like', "%{$search}%");
            });
        }

        $statsQuery = clone $query;
        $stats = [
            'total' => $statsQuery->count(),
            'male' => (clone $statsQuery)->where('m.kdjenkel', '1')->count(),
            'female' => (clone $statsQuery)->where('m.kdjenkel', '2')->count(),
        ];

        $employees = $query->orderBy('m.nama')->paginate($request->per_page ?? 15);
        $employees->getCollection()->transform(function ($emp) {
            $emp->skpd = $emp->nama_skpd ? ['nama_skpd' => $emp->nama_skpd] : null;
            $emp->jabatan = \App\Models\MasterPegawai::jenisLabel($emp->kd_jns_peg);
            $emp->status = 'Aktif';
            $emp->documents = [];
            return $emp;
        });

        return response()->json([
            'success' => true,
            'data' => $employees,
            'stats' => $stats,
        ]);
    }

    /**
     * Export employees to Excel or PDF
     */
    public function export(Request $request)
    {
        $query = Employee::query()->with('skpd');

        // Apply same filters as index
        if ($request->has('status') && $request->status !== 'Semua') {
            $query->where('status', $request->status);
        }

        if ($request->has('gender') && $request->gender !== 'Semua') {
            $value = $request->gender === 'Laki-laki' ? 'LAKI - LAKI' : 'PEREMPUAN';
            $query->where('jk', $value);
        }

        if ($request->user()->isAdminSkpd()) {
            $query->where('idskpd', $request->user()->institution);
        } elseif ($request->has('skpd_id')) {
            $query->where('idskpd', $request->skpd_id);
        }

        if ($request->has('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('nama', 'like', "%{$search}%")
                    ->orWhere('nip', 'like', "%{$search}%")
                    ->orWhere('nik', 'like', "%{$search}%");
            });
        }

        $employees = $query->orderBy('nama')->get()->toArray();
        $format = $request->input('format', 'excel');
        $filename = 'data_pegawai_' . date('Ymd_His');

        if ($format === 'pdf') {
            $pdf = Pdf::loadView('exports.employees-pdf', [
                'data' => $employees,
                'total' => count($employees),
            ]);

            $pdf->setPaper('a4', 'landscape');

            return $pdf->download($filename . '.pdf');
        }

        return response()->json(['success' => false, 'message' => 'Export PPPK-PW sudah dinonaktifkan. Gunakan export pada menu Data Gaji PNS/PPPK.'], 410);
    }

    /**
     * Detail pegawai
     */
    public function show($id)
    {
        return response()->json([
            'success' => true,
            'data' => $this->findMasterEmployee($id),
        ]);
    }

    /**
     * Tambah pegawai baru
     */
    public function store(Request $request)
    {
        if ($request->user() && $request->user()->isOperator()) {
            return response()->json(['success' => false, 'message' => 'Anda tidak memiliki hak akses untuk menambah pegawai.'], 403);
        }

        $validated = $request->validate([
            'idskpd' => 'required|exists:skpd,id_skpd',
            'nip' => 'required|string|unique:pegawai_pw,nip',
            'nik' => 'nullable|string',
            'nama' => 'required|string',
            'tempat_lahir' => 'nullable|string',
            'tgl_lahir' => 'nullable|date',
            'jk' => 'required|in:LAKI - LAKI,PEREMPUAN',
            'status' => 'nullable|string',
            'no_hp' => 'nullable|string',
            'agama' => 'nullable|string',
            'golru' => 'nullable|string',
            'tmt_golru' => 'nullable|date',
            'jabatan' => 'nullable|string',
            'eselon' => 'nullable|string',
            'jenis_jabatan' => 'nullable|string',
            'tmt_jabatan' => 'nullable|date',
            'upt' => 'nullable|string',
            'satker' => 'nullable|string',
            'mk_thn' => 'nullable|integer',
            'mk_bln' => 'nullable|integer',
            'tk_ijazah' => 'nullable|string',
            'nm_pendidikan' => 'nullable|string',
            'th_lulus' => 'nullable|string',
            'keterangan' => 'nullable|string',
            'gapok' => 'nullable|numeric',
            'tunjangan' => 'nullable|numeric',
            'pajak' => 'nullable|numeric',
            'iwp' => 'nullable|numeric',
            'potongan' => 'nullable|numeric',
            'sumber_dana' => 'nullable|in:APBD,BLUD',
        ]);

        $employee = Employee::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Pegawai berhasil ditambahkan',
            'data' => $employee->load('skpd'),
        ], 201);
    }

    /**
     * Update pegawai
     */
    public function update(Request $request, $id)
    {
        if ($request->user() && $request->user()->isOperator()) {
            return response()->json(['success' => false, 'message' => 'Anda tidak memiliki hak akses untuk mengubah data pegawai.'], 403);
        }

        $employee = Employee::findOrFail($id);

        $validated = $request->validate([
            'idskpd' => 'sometimes|exists:skpd,id_skpd',
            'nip' => 'sometimes|string|unique:pegawai_pw,nip,' . $id,
            'nik' => 'nullable|string',
            'nama' => 'sometimes|string',
            'tempat_lahir' => 'nullable|string',
            'tgl_lahir' => 'nullable|date',
            'jk' => 'sometimes|in:LAKI - LAKI,PEREMPUAN',
            'status' => 'nullable|string',
            'no_hp' => 'nullable|string',
            'agama' => 'nullable|string',
            'golru' => 'nullable|string',
            'tmt_golru' => 'nullable|date',
            'jabatan' => 'nullable|string',
            'eselon' => 'nullable|string',
            'jenis_jabatan' => 'nullable|string',
            'tmt_jabatan' => 'nullable|date',
            'upt' => 'nullable|string',
            'satker' => 'nullable|string',
            'mk_thn' => 'nullable|integer',
            'mk_bln' => 'nullable|integer',
            'tk_ijazah' => 'nullable|string',
            'nm_pendidikan' => 'nullable|string',
            'th_lulus' => 'nullable|string',
            'keterangan' => 'nullable|string',
            'gapok' => 'nullable|numeric',
            'tunjangan' => 'nullable|numeric',
            'pajak' => 'nullable|numeric',
            'iwp' => 'nullable|numeric',
            'potongan' => 'nullable|numeric',
            'sumber_dana' => 'nullable|in:APBD,BLUD',
        ]);

        $oldNip = $employee->nip;
        $employee->update($validated);

        // Jika NIP berubah, sinkronkan ke tabel users
        if (!empty($validated['nip']) && $oldNip && $validated['nip'] !== $oldNip) {
            $newNip = $validated['nip'];
            if (\Illuminate\Support\Facades\Schema::hasTable('users')) {
                \Illuminate\Support\Facades\DB::table('users')->where('nip', $oldNip)->update(['nip' => $newNip]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Data pegawai berhasil diperbarui',
            'data' => $employee->load('skpd'),
        ]);
    }

    /**
     * Hapus pegawai
     */
    public function destroy(Request $request, $id)
    {
        if ($request->user() && $request->user()->isOperator()) {
            return response()->json(['success' => false, 'message' => 'Anda tidak memiliki hak akses untuk menghapus pegawai.'], 403);
        }

        $employee = Employee::findOrFail($id);
        $employee->delete();

        return response()->json([
            'success' => true,
            'message' => 'Pegawai berhasil dihapus',
        ]);
    }

    /**
     * Get payroll history for a specific employee
     */
    private function findMasterEmployee($id)
    {
        $employee = DB::table('master_pegawai as m')
            ->leftJoin('skpd as s', 'm.kdskpd', '=', DB::raw('s.kode_skpd COLLATE utf8mb4_unicode_ci'))
            ->select('m.id', 'm.nip', 'm.nama', 'm.kdskpd', 'm.kd_jns_peg', 's.nama_skpd')
            ->where('m.id', $id)
            ->first();

        abort_if(!$employee, 404, 'Pegawai tidak ditemukan');

        $employee->jabatan = \App\Models\MasterPegawai::jenisLabel($employee->kd_jns_peg);
        $employee->skpd = (object) ['nama_skpd' => $employee->nama_skpd ?? '-'];

        return $employee;
    }

    private function getPayrollHistoryRows($nip)
    {
        $map = fn ($row, $jenisPegawai) => (object) [
            'id' => $jenisPegawai . '-' . $row->id,
            'month' => (int) $row->bulan,
            'year' => (int) $row->tahun,
            'gaji_pokok' => (float) ($row->gaji_pokok ?? 0),
            'tunjangan' => (float) (($row->kotor ?? 0) - ($row->gaji_pokok ?? 0)),
            'potongan' => (float) ($row->total_potongan ?? 0),
            'pajak' => (float) ($row->pot_pph ?? 0),
            'iwp' => (float) ($row->pot_iwp ?? 0),
            'total_bersih' => (float) ($row->bersih ?? 0),
            'notes' => trim($jenisPegawai . ' · ' . ($row->jenis_gaji ?? 'Induk')),
            'created_at' => $row->created_at ?? null,
        ];

        $pns = DB::table('gaji_pns')->where('nip', $nip)->get()->map(fn ($r) => $map($r, 'PNS'));
        $pppk = DB::table('gaji_pppk')->where('nip', $nip)->get()->map(fn ($r) => $map($r, 'PPPK'));

        return $pns->concat($pppk)
            ->sortByDesc(fn ($item) => $item->year * 100 + $item->month)
            ->values();
    }

    public function payrollHistory($id)
    {
        $employee = $this->findMasterEmployee($id);
        $history = $this->getPayrollHistoryRows($employee->nip);

        return response()->json([
            'success' => true,
            'employee' => $employee,
            'data' => $history,
        ]);
    }

    /**
     * Get Gaji Pokok history for a specific employee (from HIS_GPOK)
     */
    public function gpokHistory($id)
    {
        $employee = $this->findMasterEmployee($id);

        $history = \App\Models\HistoryGajiPokok::where('nip', $employee->nip)
            ->orderBy('tmt_berlaku', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $history,
        ]);
    }

    /**
     * Export individual payroll history to PDF
     */
    public function exportIndividualPayroll($id)
    {
        $employee = $this->findMasterEmployee($id);
        $history = $this->getPayrollHistoryRows($employee->nip);

        $pdf = Pdf::loadView('exports.individual-payroll-pdf', [
            'employee' => $employee,
            'history' => $history,
            'generated_at' => date('d/m/Y H:i:s'),
        ]);

        $pdf->setPaper('a4', 'portrait');

        $filename = 'payroll_trace_' . $employee->nip . '_' . date('YmdHis');
        return $pdf->download($filename . '.pdf');
    }

    /**
     * Get list of standard employment statuses
     */
    public function getStatuses()
    {
        return response()->json([
            'success' => true,
            'data' => Employee::getStatuses(),
        ]);
    }

    /**
     * Upload an SK document for an employee
     */
    public function uploadDocument(Request $request, $id)
    {
        if ($request->user() && $request->user()->isOperator()) {
            return response()->json(['success' => false, 'message' => 'Anda tidak memiliki hak akses untuk mengunggah dokumen.'], 403);
        }

        $employee = Employee::findOrFail($id);

        $request->validate([
            'file' => 'required|mimes:pdf,jpg,jpeg,png|max:5120', // 5MB max
            'type' => 'required|string',
            'notes' => 'nullable|string',
            'new_status' => 'nullable|string',
        ]);

        try {
            $file = $request->file('file');
            $originalName = $file->getClientOriginalName();
            $path = $file->store('documents/employees', 'public');

            $document = EmployeeDocument::create([
                'employee_id' => $id,
                'type' => $request->type,
                'file_path' => $path,
                'file_name' => $originalName,
                'status_at_upload' => $employee->status,
                'notes' => $request->notes,
            ]);

            // If a new status is provided, update the employee status as well
            if ($request->has('new_status') && in_array($request->new_status, Employee::getStatuses())) {
                $employee->update(['status' => $request->new_status]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Dokumen SK berhasil diupload.',
                'document' => $document,
                'employee_status' => $employee->status,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Gagal upload dokumen: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Update employee status manually
     */
    public function updateStatus(Request $request, $id)
    {
        if ($request->user() && $request->user()->isOperator()) {
            return response()->json(['success' => false, 'message' => 'Anda tidak memiliki hak akses untuk mengubah status pegawai.'], 403);
        }

        $employee = Employee::findOrFail($id);

        $request->validate([
            'status' => 'required|in:' . implode(',', Employee::getStatuses()),
        ]);

        $employee->update(['status' => $request->status]);

        return response()->json([
            'success' => true,
            'message' => 'Status pegawai berhasil diperbarui.',
            'status' => $employee->status,
        ]);
    }

    /**
     * Get all documents for an employee
     */
    public function getDocuments($id)
    {
        $employee = Employee::findOrFail($id);

        $documents = EmployeeDocument::where('employee_id', $id)
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($doc) {
                $doc->file_url = asset('storage/' . $doc->file_path);
                return $doc;
            });

        return response()->json([
            'success' => true,
            'data' => $documents,
        ]);
    }

    /**
     * Delete a document
     */
    public function deleteDocument(Request $request, $id, $documentId)
    {
        if ($request->user() && $request->user()->isOperator()) {
            return response()->json(['success' => false, 'message' => 'Anda tidak memiliki hak akses untuk menghapus dokumen.'], 403);
        }

        $document = EmployeeDocument::where('employee_id', $id)
            ->where('id', $documentId)
            ->firstOrFail();

        // Delete file from storage
        \Storage::disk('public')->delete($document->file_path);

        $document->delete();

        return response()->json([
            'success' => true,
            'message' => 'Dokumen berhasil dihapus.',
        ]);
    }

    /**
     * Download / Preview a document (serves file inline)
     */
    public function downloadDocument($id, $documentId)
    {
        $document = EmployeeDocument::where('employee_id', $id)
            ->where('id', $documentId)
            ->firstOrFail();

        $filePath = storage_path('app/public/' . $document->file_path);

        if (!file_exists($filePath)) {
            return response()->json([
                'success' => false,
                'message' => 'File tidak ditemukan di server.',
            ], 404);
        }

        $mimeType = mime_content_type($filePath);

        return response()->file($filePath, [
            'Content-Type' => $mimeType,
            'Content-Disposition' => 'inline; filename="' . $document->file_name . '"',
        ]);
    }

    /**
     * Get statistics for employee distribution (Ribbon view)
     */
    public function stats(Request $request)
    {
        $query = Employee::query();

        // Filter SKPD for admin_skpd
        if ($request->user()->isAdminSkpd()) {
            $query->where('idskpd', $request->user()->institution);
        }

        $summary = [
            'total' => (clone $query)->count(),
            'male' => (clone $query)->where('jk', 'LAKI - LAKI')->count(),
            'female' => (clone $query)->where('jk', 'PEREMPUAN')->count(),
        ];

        // Get count per status for ribbon
        $byStatus = (clone $query)->select('status', \Illuminate\Support\Facades\DB::raw('count(*) as count'))
            ->whereNotNull('status')
            ->groupBy('status')
            ->orderBy('count', 'desc')
            ->get();

        // Get all positions
        $byJabatan = (clone $query)->select('jabatan', \Illuminate\Support\Facades\DB::raw('count(*) as count'))
            ->whereNotNull('jabatan')
            ->groupBy('jabatan')
            ->orderBy('count', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => [
                'summary' => $summary,
                'by_status' => $byStatus,
                'by_jabatan' => $byJabatan,
            ],
        ]);
    }

    private function getNipTables()
    {
        return [
            ['table' => 'gaji_pppk', 'column' => 'nip', 'label' => 'Riwayat Gaji PPPK'],
            ['table' => 'master_pegawai', 'column' => 'nip', 'label' => 'Master Pegawai (PNS/PPPK)'],
            ['table' => 'master_keluarga', 'column' => 'nip', 'label' => 'Master Keluarga (NIP Pegawai)'],
            ['table' => 'master_keluarga', 'column' => 'nipsuamiis', 'label' => 'Master Keluarga (NIP Pasangan)'],
            ['table' => 'history_gaji_pokok', 'column' => 'nip', 'label' => 'Riwayat Gaji Pokok'],
            ['table' => 'gaji_pns', 'column' => 'nip', 'label' => 'Riwayat Gaji PNS'],
            ['table' => 'tpp_details', 'column' => 'nip', 'label' => 'Rincian TPP'],
            ['table' => 'standalone_tpp', 'column' => 'nip', 'label' => 'TPP Standalone'],
            ['table' => 'tpg_data', 'column' => 'nip', 'label' => 'Data TPG (Sertifikasi)'],
            ['table' => 'tax_statuses', 'column' => 'nip', 'label' => 'Status PTKP Pajak'],
            ['table' => 'pph21_calculations', 'column' => 'nip', 'label' => 'Kalkulasi PPh 21'],
            ['table' => 'master_pegawai_rekon', 'column' => 'nip', 'label' => 'Master Pegawai Rekon'],
            ['table' => 'bkd_pegawai', 'column' => 'nip', 'label' => 'Data BKD Pegawai'],
            ['table' => 'users', 'column' => 'nip', 'label' => 'Akun Pengguna (ESS/User)'],
        ];
    }

    /**
     * Cek data yang terkait dengan NIP lama
     */
    public function checkNip(Request $request)
    {
        $request->validate([
            'old_nip' => 'required|string',
        ]);

        $oldNip = trim($request->old_nip);
        $tables = $this->getNipTables();

        $employeeName = null;
        $employeeSkpd = null;
        $summary = [];
        $totalRecords = 0;

        foreach ($tables as $t) {
            if (!\Illuminate\Support\Facades\Schema::hasTable($t['table']) || !\Illuminate\Support\Facades\Schema::hasColumn($t['table'], $t['column'])) {
                continue;
            }

            $count = \Illuminate\Support\Facades\DB::table($t['table'])->where($t['column'], $oldNip)->count();
            if ($count > 0) {
                $summary[] = [
                    'table' => $t['table'],
                    'label' => $t['label'],
                    'count' => $count,
                ];
                $totalRecords += $count;

                // Cari nama dan unit kerja pegawai
                if (!$employeeName) {
                    $row = \Illuminate\Support\Facades\DB::table($t['table'])->where($t['column'], $oldNip)->first();
                    if ($row) {
                        $employeeName = $row->nama ?? $row->name ?? null;
                        $employeeSkpd = $row->skpd ?? $row->satker ?? $row->nmsatker ?? null;
                    }
                }
            }
        }

        if ($totalRecords === 0) {
            return response()->json([
                'success' => false,
                'message' => "Data dengan NIP '{$oldNip}' tidak ditemukan di sistem.",
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'old_nip' => $oldNip,
                'name' => $employeeName ?: 'Nama tidak tercantum',
                'skpd' => $employeeSkpd ?: '-',
                'total_records' => $totalRecords,
                'details' => $summary,
            ],
        ]);
    }

    /**
     * Proses perbarui NIP lama ke NIP baru secara menyeluruh
     */
    public function changeNip(Request $request)
    {
        if ($request->user() && $request->user()->isOperator()) {
            return response()->json(['success' => false, 'message' => 'Anda tidak memiliki hak akses untuk mengubah NIP pegawai.'], 403);
        }

        $request->validate([
            'old_nip' => 'required|string',
            'new_nip' => 'required|string|different:old_nip',
        ]);

        $oldNip = trim($request->old_nip);
        $newNip = trim($request->new_nip);

        // Cek apakah NIP baru sudah digunakan di tabel master
        $conflictTables = ['master_pegawai'];
        foreach ($conflictTables as $table) {
            if (\Illuminate\Support\Facades\Schema::hasTable($table) && \Illuminate\Support\Facades\Schema::hasColumn($table, 'nip')) {
                if (\Illuminate\Support\Facades\DB::table($table)->where('nip', $newNip)->exists()) {
                    return response()->json([
                        'success' => false,
                        'message' => "NIP baru '{$newNip}' sudah digunakan di tabel {$table}. Harap periksa kembali.",
                    ], 422);
                }
            }
        }

        \Illuminate\Support\Facades\DB::beginTransaction();
        try {
            $tables = $this->getNipTables();
            $updated = [];

            foreach ($tables as $t) {
                if (!\Illuminate\Support\Facades\Schema::hasTable($t['table']) || !\Illuminate\Support\Facades\Schema::hasColumn($t['table'], $t['column'])) {
                    continue;
                }

                $query = \Illuminate\Support\Facades\DB::table($t['table'])->where($t['column'], $oldNip);

                if ($t['table'] === 'master_pegawai' && $t['column'] === 'nip') {
                    $updateData = ['nip' => $newNip];
                    if (\Illuminate\Support\Facades\Schema::hasColumn('master_pegawai', 'niplama')) {
                        $updateData['niplama'] = $oldNip;
                    }
                    $affected = $query->update($updateData);
                } else {
                    $affected = $query->update([$t['column'] => $newNip]);
                }

                if ($affected > 0) {
                    $updated[] = [
                        'table' => $t['table'],
                        'label' => $t['label'],
                        'affected' => $affected,
                    ];
                }
            }

            \Illuminate\Support\Facades\DB::commit();

            return response()->json([
                'success' => true,
                'message' => "NIP berhasil diperbarui dari {$oldNip} menjadi {$newNip}.",
                'data' => [
                    'old_nip' => $oldNip,
                    'new_nip' => $newNip,
                    'updated_tables' => $updated,
                ],
            ]);
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan saat memperbarui database: ' . $e->getMessage(),
            ], 500);
        }
    }
}

