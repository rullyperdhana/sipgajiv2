<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class BudgetPredictionController extends Controller
{
    /**
     * Get budget prediction for next year
     */
    public function index(Request $request)
    {
        $user = auth()->user();
        $isSuperAdmin = $user && $user->role === 'superadmin';

        $growthFactor = $request->query('growth_factor', 5);
        $salaryIncreasePct = $request->query('salary_increase_pct', 0);
        $newHireCount = $request->query('new_hire_count', 0);
        $newHireAvgSalary = $request->query('new_hire_avg_salary', 3000000);
        $category = $request->query('category');
        
        // If category not provided, default based on role
        if (!$category) {
            $category = $isSuperAdmin ? 'pw' : 'pns';
        }

        // Restrict PW for non-superadmins
        if ($category === 'pw' && !$isSuperAdmin) {
            return response()->json([
                'success' => false, 
                'message' => 'Anda tidak memiliki akses ke data PPPK-PW.'
            ], 403);
        }

        $params = [
            'growthFactor' => $growthFactor,
            'salaryIncreasePct' => $salaryIncreasePct,
            'newHireCount' => $newHireCount,
            'newHireAvgSalary' => $newHireAvgSalary,
            'request' => $request
        ];

        if ($category === 'pw') {
            return $this->predictPW($params);
        } elseif ($category === 'pns') {
            return $this->predictMasterPegawai('gaji_pns', $params);
        } elseif ($category === 'pppk') {
            return $this->predictMasterPegawai('gaji_pppk', $params);
        }

        return response()->json(['success' => false, 'message' => 'Kategori tidak valid.']);
    }

    private function predictPW(array $params)
    {
        return response()->json(['success' => false, 'message' => 'Kategori PPPK-PW sudah dinonaktifkan.'], 410);
    }


    private function predictMasterPegawai($table, array $params)
    {
        $growthFactor = $params['growthFactor'];
        $salaryIncreasePct = $params['salaryIncreasePct'];
        $newHireCount = $params['newHireCount'];
        $newHireAvgSalary = $params['newHireAvgSalary'];
        $request = $params['request'];

        $now = Carbon::now()->startOfDay();
        $currentDate = $now->format('Y-m-d');
        $targetDate = $now->copy()->addYear()->format('Y-m-d');

        $user = auth()->user();
        $isSuperAdmin = $user->role === 'superadmin';
        $accessibleCodes = !$isSuperAdmin ? $user->getAccessibleSkpdCodes('pns') : null;

        $last3PeriodsQuery = DB::table($table)
            ->select('bulan', 'tahun')
            ->where('jenis_gaji', 'Induk')
            ->distinct();
        
        if ($accessibleCodes !== null) {
            $last3PeriodsQuery->whereIn('kdskpd', $accessibleCodes);
        }

        $last3Periods = $last3PeriodsQuery->orderBy('tahun', 'desc')
            ->orderBy('bulan', 'desc')
            ->limit(3)
            ->get();

        if ($last3Periods->isEmpty()) {
            return response()->json(['success' => false, 'message' => "Data {$table} tidak mencukupi untuk SKPD ini."]);
        }

        $monthlyKotor = [];
        $monthlyGajiPokok = [];
        $monthlyTunjIstri = [];
        $monthlyTunjAnak = [];
        $monthlyTunjFungsional = [];
        $monthlyTunjStruktural = [];
        $monthlyTunjUmum = [];
        $monthlyTunjBeras = [];
        $monthlyTunjPph = [];
        $monthlyTunjTpp = [];
        $monthlyTunjEselon = [];
        $monthlyTunjGuru = [];
        $monthlyPembulatan = [];

        foreach ($last3Periods as $p) {
            $query = DB::table($table)
                ->where('bulan', $p->bulan)
                ->where('tahun', $p->tahun)
                ->where('jenis_gaji', 'Induk');

            if ($accessibleCodes !== null) {
                $query->whereIn('kdskpd', $accessibleCodes);
            }

            $agg = $query->selectRaw('
                SUM(kotor) as kotor,
                SUM(gaji_pokok) as gaji_pokok,
                SUM(tunj_istri) as tunj_istri,
                SUM(tunj_anak) as tunj_anak,
                SUM(tunj_fungsional) as tunj_fungsional,
                SUM(tunj_struktural) as tunj_struktural,
                SUM(tunj_umum) as tunj_umum,
                SUM(tunj_beras) as tunj_beras,
                SUM(tunj_pph) as tunj_pph,
                SUM(tunj_tpp) as tunj_tpp,
                SUM(tunj_eselon) as tunj_eselon,
                SUM(tunj_guru) as tunj_guru,
                SUM(pembulatan) as pembulatan
            ')->first();

            $monthlyKotor[] = (float) ($agg->kotor ?? 0);
            $monthlyGajiPokok[] = (float) ($agg->gaji_pokok ?? 0);
            $monthlyTunjIstri[] = (float) ($agg->tunj_istri ?? 0);
            $monthlyTunjAnak[] = (float) ($agg->tunj_anak ?? 0);
            $monthlyTunjFungsional[] = (float) ($agg->tunj_fungsional ?? 0);
            $monthlyTunjStruktural[] = (float) ($agg->tunj_struktural ?? 0);
            $monthlyTunjUmum[] = (float) ($agg->tunj_umum ?? 0);
            $monthlyTunjBeras[] = (float) ($agg->tunj_beras ?? 0);
            $monthlyTunjPph[] = (float) ($agg->tunj_pph ?? 0);
            $monthlyTunjTpp[] = (float) ($agg->tunj_tpp ?? 0);
            $monthlyTunjEselon[] = (float) ($agg->tunj_eselon ?? 0);
            $monthlyTunjGuru[] = (float) ($agg->tunj_guru ?? 0);
            $monthlyPembulatan[] = (float) ($agg->pembulatan ?? 0);
        }
        
        $avgMonthlyTotal = count($monthlyKotor) > 0 ? array_sum($monthlyKotor) / count($monthlyKotor) : 0;
        
        $components = [
            ['kode' => '5.1.01.01.0001', 'nama' => 'Gaji Pokok', 'avgs' => $monthlyGajiPokok],
            ['kode' => '5.1.01.01.0002', 'nama' => 'Tunjangan Istri', 'avgs' => $monthlyTunjIstri],
            ['kode' => '5.1.01.01.0003', 'nama' => 'Tunjangan Anak', 'avgs' => $monthlyTunjAnak],
            ['kode' => '5.1.01.01.0004', 'nama' => 'Tunjangan Fungsional', 'avgs' => $monthlyTunjFungsional],
            ['kode' => '5.1.01.01.0005', 'nama' => 'Tunjangan Struktural', 'avgs' => $monthlyTunjStruktural],
            ['kode' => '5.1.01.01.0006', 'nama' => 'Tunjangan Umum', 'avgs' => $monthlyTunjUmum],
            ['kode' => '5.1.01.01.0007', 'nama' => 'Tunjangan Beras', 'avgs' => $monthlyTunjBeras],
            ['kode' => '5.1.01.01.0008', 'nama' => 'Tunjangan PPh', 'avgs' => $monthlyTunjPph],
            ['kode' => '5.1.01.01.0009', 'nama' => 'Tunjangan TPP', 'avgs' => $monthlyTunjTpp],
            ['kode' => '5.1.01.01.0010', 'nama' => 'Tunjangan Eselon', 'avgs' => $monthlyTunjEselon],
            ['kode' => '5.1.01.01.0011', 'nama' => 'Tunjangan Guru', 'avgs' => $monthlyTunjGuru],
            ['kode' => '5.1.01.01.0012', 'nama' => 'Pembulatan', 'avgs' => $monthlyPembulatan],
        ];

        $breakdown = [];
        $calculatedSum = 0;
        foreach ($components as $c) {
            $avg = count($c['avgs']) > 0 ? array_sum($c['avgs']) / count($c['avgs']) : 0;
            
            // Apply salary increase ONLY to Gaji Pokok if specified
            $factor = ($c['nama'] === 'Gaji Pokok') ? (1 + ($salaryIncreasePct / 100)) : 1;
            
            $amount = ($avg * 14) * (1 + ($growthFactor / 100)) * $factor;
            $breakdown[] = [
                'kode' => $c['kode'],
                'nama' => $c['nama'],
                'amount' => $amount
            ];
            $calculatedSum += $amount;
        }

        // 1.1 New Hire Simulation
        $newHireCost = 0;
        if ($newHireCount > 0) {
            $newHireCost = $newHireCount * $newHireAvgSalary * 13;
            $breakdown[] = [
                'kode' => '5.1.01.01.9999',
                'nama' => "Simulasi Pegawai Baru (" . strtoupper(explode('_', $table)[1]) . ")",
                'amount' => $newHireCost
            ];
        }

        // Add "Lain-lain" for mapping errors or missing columns to ensure total matches
        $remainder = ($avgMonthlyTotal * 14 * (1 + ($growthFactor / 100))) - $calculatedSum;
        if ($remainder > 0) {
            $breakdown[] = [
                'kode' => '5.1.01.99.9999',
                'nama' => 'Tunjangan Lainnya',
                'amount' => $remainder
            ];
        }

        // 2. Optimized Retirement Search using SQL
        $retiredQuery = DB::table('master_pegawai')
            ->leftJoin('satkers', function($join) {
                $join->on('master_pegawai.kdskpd', '=', 'satkers.kdskpd')
                    ->on('master_pegawai.kdsatker', '=', 'satkers.kdsatker');
            })
            ->whereIn('master_pegawai.kdstapeg', [1, 2, 3, 4, 5, 11, 12])
            ->whereNotNull('master_pegawai.tgllhr')
            ->where(function($q) use ($table) {
                if ($table === 'gaji_pns') $q->where('master_pegawai.kd_jns_peg', '<', 3);
                else $q->where('master_pegawai.kd_jns_peg', '>=', 3);
            })
            ->whereRaw("DATE_ADD(master_pegawai.tgllhr, INTERVAL COALESCE(master_pegawai.bup, 58) YEAR) BETWEEN ? AND ?", [$currentDate, $targetDate]);

        if (!$isSuperAdmin) {
            $retiredQuery->whereIn('master_pegawai.kdskpd', $user->getAccessibleSkpdCodes('pns'));
        }

        $retiringEmployees = $retiredQuery->select('master_pegawai.*', 'satkers.nmsatker as skpd_name')
            ->get();

        $totalRetirementReduction = 0;
        foreach ($retiringEmployees as $emp) {
            // Estimate salary using kotor (Gross)
            $lastSalary = (float) ($emp->kotor ?? 0);
            
            $bup = (int) ($emp->bup ?? 58);
            $retirementDate = Carbon::parse($emp->tgllhr)->addYears($bup);
            $monthsRemaining = $now->diffInMonths($retirementDate);
            if ($monthsRemaining < 12) {
                $totalRetirementReduction += (14 - $monthsRemaining) * $lastSalary;
            }
        }

        // 3. KGB Simulation using SQL (Using tmtkgbyad)
        $kgbQuery = DB::table('master_pegawai')
            ->whereIn('kdstapeg', [1, 2, 3, 4, 5, 11, 12])
            ->whereNotNull('tmtkgbyad')
            ->where(function($q) use ($table) {
                if ($table === 'gaji_pns') $q->where('kd_jns_peg', '<', 3);
                else $q->where('kd_jns_peg', '>=', 3);
            })
            ->whereBetween('tmtkgbyad', [$currentDate, $targetDate]);

        if (!$isSuperAdmin) {
            $kgbQuery->whereIn('kdskpd', $user->getAccessibleSkpdCodes('pns'));
        }

        $kgbEmployeesCount = $kgbQuery->count();

        $avgGapok = DB::table('master_pegawai')->whereIn('kdstapeg', [1, 2, 3, 4, 5, 11, 12])->avg('gapok') ?: 0;
        $totalKgbIncrease = $kgbEmployeesCount * ($avgGapok * 0.03) * 6;

        // 4. KP (Kenaikan Pangkat) Simulation using SQL
        $kpQuery = DB::table('master_pegawai')
            ->whereIn('kdstapeg', [1, 2, 3, 4, 5, 11, 12])
            ->whereNotNull('blgolt')
            ->where(function($q) use ($table) {
                if ($table === 'gaji_pns') $q->where('kd_jns_peg', '<', 3);
                else $q->where('kd_jns_peg', '>=', 3);
            })
            ->whereRaw("MOD(TIMESTAMPDIFF(YEAR, blgolt, DATE_ADD(?, INTERVAL 1 YEAR)), 4) = 0", [$currentDate]);

        if (!$isSuperAdmin) {
            $kpQuery->whereIn('kdskpd', $user->getAccessibleSkpdCodes('pns'));
        }

        $kpEmployeesCount = $kpQuery->count();

        $totalKpIncrease = $kpEmployeesCount * ($avgGapok * 0.06) * 6;

        return $this->formatResponse(
            $growthFactor, 
            $avgMonthlyTotal, 
            $retiringEmployees, 
            $totalRetirementReduction,
            $kgbEmployeesCount,
            $totalKgbIncrease,
            $kpEmployeesCount,
            $totalKpIncrease,
            $breakdown,
            $newHireCost
        );
    }

    private function formatResponse($growthFactor, $avgMonthlyTotal, $retiringEmployees, $totalRetirementReduction, $kgbCount = 0, $kgbAmount = 0, $kpCount = 0, $kpAmount = 0, $breakdown = [], $newHireCost = 0)
    {
        $baseYearly = $avgMonthlyTotal * 14;
        $afterEvents = $baseYearly - $totalRetirementReduction + $kgbAmount + $kpAmount + $newHireCost;
        $finalForecast = $afterEvents * (1 + ($growthFactor / 100));

        // Adjust breakdown total to exactly match finalForecast
        $breakdownTotal = array_sum(array_column($breakdown, 'amount'));
        if ($breakdownTotal > 0) {
            $ratio = $finalForecast / $breakdownTotal;
            foreach ($breakdown as &$item) {
                $item['amount'] *= $ratio;
            }
        }

        return response()->json([
            'success' => true,
            'data' => [
                'parameters' => [
                    'growth_factor' => (float) $growthFactor,
                    'salary_increase_pct' => (float) ($params['salaryIncreasePct'] ?? 0),
                    'new_hire_count' => (int) ($params['newHireCount'] ?? 0),
                    'avg_monthly_base' => (float) $avgMonthlyTotal,
                ],
                'factors' => [
                    'retiring_count' => $retiringEmployees->count(),
                    'retirement_savings' => (float) $totalRetirementReduction,
                    'kgb_count' => $kgbCount,
                    'kgb_investment' => (float) $kgbAmount,
                    'kp_count' => $kpCount,
                    'kp_investment' => (float) $kpAmount,
                ],
                'projection' => [
                    'base_yearly' => (float) $baseYearly,
                    'with_events' => (float) $afterEvents,
                    'final_forecast' => (float) $finalForecast,
                    'monthly_avg_forecast' => (float) ($finalForecast / 12)
                ],
                'breakdown' => $breakdown,
                'retiring_list' => $retiringEmployees->values()->map(function($e) {
                    $bup = (int) ($e->usia_bup ?? $e->bup ?? 58);
                    $dob = $e->tgl_lahir ?? $e->tgllhr ?? null;
                    $retirementDate = null;
                    if ($dob) {
                        try {
                            $retirementDate = Carbon::parse($dob)->addYears($bup)->format('Y-m-d');
                        } catch (\Exception $ex) {}
                    }
                    
                    return [
                        'nama' => $e->nama ?? 'N/A',
                        'nip' => $e->nip ?? 'N/A',
                        'tgl_lahir' => $dob,
                        'retirement_date' => $retirementDate,
                        'bup' => $bup,
                        'skpd' => property_exists($e, 'skpd_name') ? $e->skpd_name : (property_exists($e, 'skpd') ? $e->skpd : null)
                    ];
                })
            ]
        ]);
    }
}
