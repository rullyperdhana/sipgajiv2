<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Skpd;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

use App\Traits\CacheClearer;

class DashboardService
{
    use CacheClearer;
    public function getIndexData($user)
    {
        return [
            'summary' => [
                'total_employees' => 0,
                'active_employees' => 0,
                'monthly_payment' => 0.0,
                'total_skpd' => 0,
            ],
            'distribution' => [
                'gender' => [],
                'status' => [],
                'funding' => [],
                'by_jabatan' => [],
                'composition' => [],
            ],
            'charts' => [
                'employees_per_skpd' => [],
                'payment_trend' => [],
            ],
        ];
    }

    public function getExecutiveSummaryData($month, $year)
    {
        $cacheKey = "executive_summary_{$year}_{$month}";

        return Cache::remember($cacheKey, now()->addHours(24), function () use ($month, $year) {
            // 1. Employee Counts
            $totalPns = DB::table('gaji_pns')->where('bulan', $month)->where('tahun', $year)->count(DB::raw('DISTINCT nip'));
            $totalPppk = DB::table('gaji_pppk')->where('bulan', $month)->where('tahun', $year)->count(DB::raw('DISTINCT nip'));
            
            $totalPwApbd = 0;
            $totalPwBlud = 0;
            $totalPw = 0;

            // 2. Monthly Expenditure (pure salary gross)
            $expPns = (float) DB::table('gaji_pns')->where('bulan', $month)->where('tahun', $year)->sum(DB::raw('kotor - IFNULL(tunj_tpp, 0)'));
            $expPppk = (float) DB::table('gaji_pppk')->where('bulan', $month)->where('tahun', $year)->sum(DB::raw('kotor - IFNULL(tunj_tpp, 0)'));
            
            $expPwApbd = 0.0;
            $expPwBlud = 0.0;
            $expPw = 0.0;

            // 3. TPP & Tax Totals (resolve from tpp_details or fallback to table tunj_tpp)
            $tppDetailsPns = DB::table('tpp_details')
                ->where('year', $year)
                ->where('month', $month)
                ->where('employee_type', 'pns')
                ->sum('yang_dibayarkan_transfer');
            $tppPns = $tppDetailsPns > 0 
                ? (float) $tppDetailsPns 
                : (float) DB::table('gaji_pns')->where('bulan', $month)->where('tahun', $year)->sum('tunj_tpp');

            $tppDetailsPppk = DB::table('tpp_details')
                ->where('year', $year)
                ->where('month', $month)
                ->where('employee_type', 'pppk')
                ->sum('yang_dibayarkan_transfer');
            $tppPppk = $tppDetailsPppk > 0 
                ? (float) $tppDetailsPppk 
                : (float) DB::table('gaji_pppk')->where('bulan', $month)->where('tahun', $year)->sum('tunj_tpp');

            $tppStandalone = (float) DB::table('standalone_tpp')->where('month', $month)->where('year', $year)->sum('nilai');

            $taxPns = (float) DB::table('gaji_pns')->where('bulan', $month)->where('tahun', $year)->sum('pot_pph');
            $taxPppk = (float) DB::table('gaji_pppk')->where('bulan', $month)->where('tahun', $year)->sum('pot_pph');

            // 4. Yearly Realization (Jan-Dec for the current year)
            $yearlyRealization = [];
            $monthsArr = [
                1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April', 
                5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus', 
                9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
            ];

            // Pre-aggregate all 12 months in 4 queries instead of ~120 per-month queries
            $pnsMonthly = DB::table('gaji_pns')
                ->where('tahun', $year)
                ->groupBy('bulan')
                ->selectRaw("
                    bulan,
                    SUM(CASE WHEN jenis_gaji NOT IN ('THR','Gaji 13') THEN kotor - IFNULL(tunj_tpp, 0) ELSE 0 END) as gaji,
                    SUM(CASE WHEN jenis_gaji = 'THR' THEN kotor - IFNULL(tunj_tpp, 0) ELSE 0 END) as thr,
                    SUM(CASE WHEN jenis_gaji = 'Gaji 13' THEN kotor - IFNULL(tunj_tpp, 0) ELSE 0 END) as gaji13,
                    SUM(IFNULL(tunj_tpp, 0)) as tunj_tpp,
                    COUNT(DISTINCT nip) as emp_count
                ")
                ->get()->keyBy('bulan');

            $pppkMonthly = DB::table('gaji_pppk')
                ->where('tahun', $year)
                ->groupBy('bulan')
                ->selectRaw("
                    bulan,
                    SUM(CASE WHEN jenis_gaji NOT IN ('THR','Gaji 13') THEN kotor - IFNULL(tunj_tpp, 0) ELSE 0 END) as gaji,
                    SUM(CASE WHEN jenis_gaji = 'THR' THEN kotor - IFNULL(tunj_tpp, 0) ELSE 0 END) as thr,
                    SUM(CASE WHEN jenis_gaji = 'Gaji 13' THEN kotor - IFNULL(tunj_tpp, 0) ELSE 0 END) as gaji13,
                    SUM(IFNULL(tunj_tpp, 0)) as tunj_tpp,
                    COUNT(DISTINCT nip) as emp_count
                ")
                ->get()->keyBy('bulan');

            $tppMonthly = DB::table('tpp_details')
                ->where('year', $year)
                ->whereIn('employee_type', ['pns', 'pppk'])
                ->groupBy('month', 'employee_type')
                ->selectRaw('month, employee_type, SUM(yang_dibayarkan_transfer) as total')
                ->get()
                ->groupBy('month');

            $standaloneMonthly = DB::table('standalone_tpp')
                ->where('year', $year)
                ->groupBy('month')
                ->selectRaw('month, SUM(nilai) as total')
                ->pluck('total', 'month');

            for ($m = 1; $m <= 12; $m++) {
                $pnsRow = $pnsMonthly->get($m);
                $pppkRow = $pppkMonthly->get($m);
                $tppRows = $tppMonthly->get($m, collect())->keyBy('employee_type');

                $mGajiPns = (float) ($pnsRow->gaji ?? 0);
                $mThrPns = (float) ($pnsRow->thr ?? 0);
                $mGaji13Pns = (float) ($pnsRow->gaji13 ?? 0);
                $mTppDetailsPns = (float) ($tppRows->get('pns')->total ?? 0);
                $mTppPns = $mTppDetailsPns > 0 ? $mTppDetailsPns : (float) ($pnsRow->tunj_tpp ?? 0);

                $mGajiPppk = (float) ($pppkRow->gaji ?? 0);
                $mThrPppk = (float) ($pppkRow->thr ?? 0);
                $mGaji13Pppk = (float) ($pppkRow->gaji13 ?? 0);
                $mTppDetailsPppk = (float) ($tppRows->get('pppk')->total ?? 0);
                $mTppPppk = $mTppDetailsPppk > 0 ? $mTppDetailsPppk : (float) ($pppkRow->tunj_tpp ?? 0);

                $mPwApbd = 0.0;
                $mPwBlud = 0.0;
                $mPw = 0.0;

                $mEmpPns = (int) ($pnsRow->emp_count ?? 0);
                $mEmpPppk = (int) ($pppkRow->emp_count ?? 0);
                $mEmpPw = 0;

                $mStandaloneTpp = (float) ($standaloneMonthly[$m] ?? 0);

                $mPnsTotal = $mGajiPns + $mThrPns + $mGaji13Pns + $mTppPns + $mStandaloneTpp;
                $mPppkTotal = $mGajiPppk + $mThrPppk + $mGaji13Pppk + $mTppPppk;

                $totalNominal = (float) ($mPnsTotal + $mPppkTotal + $mPw);
                $totalEmployees = $mEmpPns + $mEmpPppk + $mEmpPw;

                $yearlyRealization[] = [
                    'month_name' => $monthsArr[$m],
                    'month_num' => $m,
                    'nominal' => $totalNominal,
                    'employees' => $totalEmployees,
                    'status' => $totalNominal > 0 ? 'paid' : ($m < date('n') ? 'delayed' : 'upcoming'),
                    'breakdown' => [
                        'pns' => [
                            'amount' => (float) $mPnsTotal,
                            'gaji' => (float) $mGajiPns, 
                            'thr' => (float) $mThrPns,
                            'gaji13' => (float) $mGaji13Pns,
                            'tpp' => (float) ($mTppPns + $mStandaloneTpp), 
                            'employees' => $mEmpPns
                        ],
                        'pppk' => [
                            'amount' => (float) $mPppkTotal,
                            'gaji' => (float) $mGajiPppk, 
                            'thr' => (float) $mThrPppk,
                            'gaji13' => (float) $mGaji13Pppk,
                            'tpp' => (float) $mTppPppk, 
                            'employees' => $mEmpPppk
                        ],
                        'pw_apbd' => [
                            'amount' => 0.0,
                            'gaji' => 0.0,
                            'thr' => 0,
                            'gaji13' => 0,
                            'tpp' => 0,
                            'employees' => 0
                        ],
                        'pw_blud' => [
                            'amount' => 0.0,
                            'gaji' => 0.0,
                            'thr' => 0,
                            'gaji13' => 0,
                            'tpp' => 0,
                            'employees' => 0
                        ],
                        'pw' => [
                            'amount' => 0.0,
                            'gaji' => 0.0,
                            'thr' => 0,
                            'gaji13' => 0,
                            'tpp' => 0,
                            'employees' => 0
                        ],
                    ]
                ];
            }

            $yearTotal = 0;
            foreach ($yearlyRealization as $yr) {
                $yearTotal += $yr['nominal'];
            }

            return [
                'summary' => [
                    'total_expenditure' => $yearTotal,
                    'total_employees' => $totalPns + $totalPppk + $totalPw,
                    'tpp_total' => (float) ($tppPns + $tppPppk + $tppStandalone),
                    'tax_total' => (float) ($taxPns + $taxPppk),
                    'active_skpd' => DB::table('skpd')->where('is_skpd', 1)->count(),
                    'avg_per_employee' => ($totalPns + $totalPppk + $totalPw) > 0 
                        ? (float) ($yearTotal / ($totalPns + $totalPppk + $totalPw))
                        : 0,
                ],
                'categories' => [
                    ['label' => 'PNS', 'employees' => $totalPns, 'amount' => (float) ($expPns + $tppPns + $tppStandalone), 'gaji' => (float) $expPns, 'tpp' => (float) ($tppPns + $tppStandalone)],
                    ['label' => 'PPPK', 'employees' => $totalPppk, 'amount' => (float) ($expPppk + $tppPppk), 'gaji' => (float) $expPppk, 'tpp' => (float) $tppPppk],
                ],
                'yearly_realization' => $yearlyRealization,
                'current_month' => (int)$month,
                'current_year' => (int)$year,
            ];
        });
    }
}
