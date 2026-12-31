<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class AnalyticsController extends Controller
{
    /**
     * Get organization health analytics (Age & Retirement Peaks)
     */
    public function health(Request $request)
    {
        $category = $request->query('category', 'all');
        
        $user = auth()->user();
        
        // Pass relevant skpds based on category or handle inside each method
        $pwSkpdIds = $user->getAccessibleSkpds('pw');
        $pnsSkpdCodes = $user->getAccessibleSkpdCodes('pns');

        $data = [
            'age_distribution' => $this->getAgeDistribution($category, $pwSkpdIds, $pnsSkpdCodes),
            'retirement_schedule' => $this->getRetirementSchedule($category, $pwSkpdIds, $pnsSkpdCodes),
            'budget_utilization' => $this->getBudgetUtilization($pwSkpdIds),
            'growth_trends' => $this->getGrowthTrends()
        ];

        return response()->json([
            'success' => true,
            'data' => $data
        ]);
    }

    private function getAgeDistribution($category, $skpdIds = null, $skpdCodes = null)
    {
        // Define age ranges
        $ranges = [
            ['min' => 20, 'max' => 30, 'label' => '20-30 th'],
            ['min' => 31, 'max' => 40, 'label' => '31-40 th'],
            ['min' => 41, 'max' => 50, 'label' => '41-50 th'],
            ['min' => 51, 'max' => 60, 'label' => '51-60 th'],
        ];

        $results = [];

        if ($category === 'all' || $category === 'pns_pppk') {
            $pnsQuery = DB::table('master_pegawai');
            if ($skpdCodes !== null) {
                $pnsQuery->whereIn('kdskpd', $skpdCodes);
            }
            $pnsAges = $pnsQuery->select(DB::raw('TIMESTAMPDIFF(YEAR, tgllhr, CURDATE()) AS age'))
                ->get();

            foreach ($ranges as $range) {
                $count = $pnsAges->whereBetween('age', [$range['min'], $range['max']])->count();
                $results['pns_pppk'][] = ['label' => $range['label'], 'value' => $count];
            }
        }

        return $results;
    }

    private function getRetirementSchedule($category, $skpdIds = null, $skpdCodes = null)
    {
        $currentYear = Carbon::now()->year;
        $years = range($currentYear, $currentYear + 4);
        $countsByYear = collect();

        if ($category === 'all' || $category === 'pns_pppk') {
            $pnsQuery = DB::table('master_pegawai')
                ->whereNotNull('tgllhr')
                ->select(
                    DB::raw('YEAR(DATE_ADD(tgllhr, INTERVAL COALESCE(bup, 58) YEAR)) as ret_year'),
                    DB::raw('COUNT(*) as total')
                )
                ->groupBy('ret_year')
                ->havingBetween('ret_year', [$currentYear, $currentYear + 4]);

            if ($skpdCodes !== null) {
                $pnsQuery->whereIn('kdskpd', $skpdCodes);
            }
            $countsByYear = $pnsQuery->pluck('total', 'ret_year');
        }

        return array_map(fn ($year) => [
            'year' => $year,
            'count' => (int) ($countsByYear[$year] ?? 0),
        ], $years);
    }

    private function getBudgetUtilization($skpdIds = null)
    {
        return DB::table('gaji_pns')
            ->select('bulan as month', 'tahun as year', DB::raw('SUM(bersih) as total'))
            ->groupBy('tahun', 'bulan')
            ->orderByDesc('tahun')
            ->orderByDesc('bulan')
            ->limit(12)
            ->get()
            ->reverse()
            ->values();
    }

    private function getGrowthTrends()
    {
        // Cumulative spending over year
        return [];
    }
}
