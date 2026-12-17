<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Ticket;
use App\Models\MasterKategori;
use App\Enums\TicketStatus;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    public function index(Request $request)
    {
        return redirect()->route('support.recap.diagram', $request->query());
    }

    private function getMonthExpression(): string
    {
        $driver = DB::connection()->getDriverName();
        return match ($driver) {
            'pgsql' => 'CAST(EXTRACT(MONTH FROM tanggal_input) AS INTEGER)',
            'sqlite' => "CAST(strftime('%m', tanggal_input) AS INTEGER)",
            default => 'MONTH(tanggal_input)',
        };
    }

    public function diagram(Request $request)
    {
        $year = (int)$request->input('year', date('Y'));
        $monthExpr = $this->getMonthExpression();

        // FR-10A: Monthly Bar Chart Data (Grouping by month based on tanggal_input)
        $monthlyTickets = Ticket::select(
            DB::raw("{$monthExpr} as month"),
            DB::raw('COUNT(*) as total')
        )
        ->whereYear('tanggal_input', $year)
        ->groupBy(DB::raw($monthExpr))
        ->pluck('total', 'month')->toArray();

        $chartData = [];
        for ($i = 1; $i <= 12; $i++) {
            $chartData[] = (int)($monthlyTickets[$i] ?? $monthlyTickets[(string)$i] ?? 0);
        }

        return view('support.recap-diagram', compact('year', 'chartData'));
    }

    public function table(Request $request)
    {
        $year = (int)$request->input('year', date('Y'));
        $monthExpr = $this->getMonthExpression();

        // FR-10B: Category Crosstab (All tickets based on tanggal_input, matching the diagram)
        $kategoris = MasterKategori::all();
        
        $crosstabData = Ticket::select(
            'kategori_id',
            DB::raw("{$monthExpr} as month"),
            DB::raw('COUNT(*) as total')
        )
        ->whereYear('tanggal_input', $year)
        ->groupBy('kategori_id', DB::raw($monthExpr))
        ->get();

        $crosstab = [];
        foreach ($kategoris as $kat) {
            $crosstab[$kat->kategori_id] = [
                'nama' => $kat->nama_kategori,
                'months' => array_fill(1, 12, 0),
                'total_year' => 0
            ];
        }
        
        $crosstab['uncategorized'] = [
            'nama' => 'Belum ada Kategori',
            'months' => array_fill(1, 12, 0),
            'total_year' => 0
        ];

        foreach ($crosstabData as $data) {
            $catId = $data->kategori_id ?: 'uncategorized';
            $m = (int)$data->month;
            if (isset($crosstab[$catId]) && $m >= 1 && $m <= 12) {
                $crosstab[$catId]['months'][$m] = (int)$data->total;
                $crosstab[$catId]['total_year'] += (int)$data->total;
            }
        }

        return view('support.recap-table', compact('year', 'crosstab'));
    }

    public function detail(Request $request)
    {
        $year = $request->input('year', date('Y'));
        $month = $request->input('month', date('n'));

        // Ambil tiket berdasarkan tanggal_input pada bulan dan tahun terpilih
        $tickets = Ticket::with(['pelapor.instansi', 'kategori', 'picSupport'])
            ->whereYear('tanggal_input', $year)
            ->whereMonth('tanggal_input', $month)
            ->orderBy('tanggal_input', 'asc')
            ->get();

        $monthName = __('messages.month_' . (int)$month);

        return view('support.recap-detail', compact('tickets', 'year', 'month', 'monthName'));
    }

    public function historyPic(Request $request)
    {
        $query = Ticket::with(['pelapor.instansi', 'kategori', 'picSupport', 'logs.user'])
            ->whereNotNull('pic_support_id');

        if ($request->filled('search')) {
            $search = $request->search;
            $likeOp = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
            $query->where(function($q) use ($search, $likeOp) {
                $q->where('ticket_id', $likeOp, "%{$search}%")
                  ->orWhere('permasalahan', $likeOp, "%{$search}%")
                  ->orWhereHas('pelapor.instansi', function($iq) use ($search, $likeOp) {
                      $iq->where('nama_instansi', $likeOp, "%{$search}%");
                  });
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('pic_id')) {
            $query->where('pic_support_id', $request->pic_id);
        }

        $tickets = $query->orderBy('updated_at', 'desc')->paginate(15)->appends($request->all());

        $supportUsers = \App\Models\User::whereIn('role', [\App\Enums\UserRole::SUPPORT->value, \App\Enums\UserRole::SUPERADMIN->value])->get();

        return view('support.recap-history-pic', compact('tickets', 'supportUsers'));
    }

    public function templateSurat(Request $request)
    {
        // 1. Scan folder public/templates/ untuk mendapatkan daftar semua template
        $templateFiles = glob(public_path('templates/*.{docx,doc,pdf}'), GLOB_BRACE) ?: [];
        $allTemplates = array_map(function($path) {
            return basename($path);
        }, $templateFiles);

        // 2. Query tiket yang menggunakan template surat
        $query = \App\Models\Ticket::whereNotNull('template_laporan')->where('template_laporan', '!=', '');

        if ($request->filled('template')) {
            $query->where('template_laporan', $request->template);
        }

        $tickets = $query->with(['pelapor.instansi', 'picSupport'])
                         ->orderBy('updated_at', 'desc')
                         ->paginate(15)
                         ->appends($request->all());

        // 3. Rekap jumlah penggunaan per template
        $statsRaw = \App\Models\Ticket::whereNotNull('template_laporan')
            ->where('template_laporan', '!=', '')
            ->selectRaw('template_laporan, COUNT(*) as count')
            ->groupBy('template_laporan')
            ->pluck('count', 'template_laporan')
            ->toArray();

        // Gabungkan dengan file di folder publik agar file yang belum pernah dipakai tetap muncul dengan count 0
        $templateStats = [];
        $normalizedMap = [];
        
        foreach ($allTemplates as $tpl) {
            $norm = strtolower(str_replace(['_', '-'], ' ', $tpl));
            $normalizedMap[$norm] = $tpl;
            $templateStats[$tpl] = 0;
        }

        foreach ($statsRaw as $tpl => $cnt) {
            $norm = strtolower(str_replace(['_', '-'], ' ', $tpl));
            if (isset($normalizedMap[$norm])) {
                // Ada kecocokan dengan file fisik (abaikan beda huruf besar/kecil atau spasi/underscore)
                $actualFile = $normalizedMap[$norm];
                $templateStats[$actualFile] += $cnt;
            } else {
                // Template ada di DB tapi tidak ada di folder fisik
                $templateStats[$tpl] = $cnt;
            }
        }

        return view('support.recap-template-surat', compact('tickets', 'allTemplates', 'templateStats'));
    }
}
