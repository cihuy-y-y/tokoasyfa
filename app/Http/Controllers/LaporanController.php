<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Transaction;
use App\Models\TransactionItem;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;

class LaporanController extends Controller
{
    public function index(Request $request)
    {
        [$dari, $sampai] = $this->periode($request);

        // ---- Ringkasan + pembanding periode sebelumnya ----
        $hari       = (int) $dari->diffInDays($sampai) + 1;
        $prevSampai = $dari->copy()->subDay();
        $prevDari   = $prevSampai->copy()->subDays($hari - 1);

        $now  = $this->ringkasan($dari, $sampai);
        $prev = $this->ringkasan($prevDari, $prevSampai);

        $tren = [];
        foreach (['pendapatan', 'jumlah', 'pcs', 'rata'] as $k) {
            $tren[$k] = $this->persen($now[$k], $prev[$k]);
        }

        // ---- Grafik penjualan per hari ----
        $perHari = Transaction::lunas()->periode($dari, $sampai)
            ->selectRaw('DATE(tanggal) as hari, SUM(total) as total')
            ->groupBy('hari')
            ->pluck('total', 'hari');

        $labels = [];
        $data   = [];
        foreach (CarbonPeriod::create($dari, $sampai) as $d) {
            $labels[] = $d->copy()->locale('id')->translatedFormat('j M');
            $data[]   = (int) ($perHari[$d->format('Y-m-d')] ?? 0);
        }

        // ---- Metode pembayaran ----
        $warna = [
            'QRIS' => '#e0759a', 'Transfer Bank' => '#b57edc', 'E-Wallet' => '#f5b942',
            'COD'  => '#5bb8f0', 'Tunai' => '#34d399',
        ];
        $metodeRaw   = Transaction::lunas()->periode($dari, $sampai)
            ->selectRaw('metode, COUNT(*) as jml')->groupBy('metode')->pluck('jml', 'metode');
        $totalMetode = (int) $metodeRaw->sum();

        $metode = collect(Transaction::METODE)->map(fn ($m) => [
            'nama'    => $m,
            'jumlah'  => (int) ($metodeRaw[$m] ?? 0),
            'persen'  => $totalMetode ? round(($metodeRaw[$m] ?? 0) / $totalMetode * 100) : 0,
            'warna'   => $warna[$m],
        ])->all();

        // ---- Produk terlaris ----
        $top = TransactionItem::selectRaw('nama_produk, SUM(jumlah) as terjual, MAX(product_id) as product_id')
            ->whereHas('transaction', fn ($q) => $q->lunas()->periode($dari, $sampai))
            ->groupBy('nama_produk')
            ->orderByDesc('terjual')
            ->limit(5)
            ->get();

        $gambarProduk = Product::whereIn('id', $top->pluck('product_id')->filter())->pluck('gambar', 'id');
        $maxTerjual   = max(1, (int) $top->max('terjual'));

        // ---- Daftar transaksi ----
        $transaksi = $this->daftar($request, $dari, $sampai)->paginate(10)->withQueryString();

        $kasirList = User::whereIn('id', Transaction::whereNotNull('user_id')->select('user_id'))
            ->orderBy('name')->get(['id', 'name']);

        return view('laporan.index', [
            'dari'         => $dari,
            'sampai'       => $sampai,
            'now'          => $now,
            'tren'         => $tren,
            'grafik'       => ['labels' => $labels, 'data' => $data],
            'metode'       => $metode,
            'totalMetode'  => $totalMetode,
            'top'          => $top,
            'gambarProduk' => $gambarProduk,
            'maxTerjual'   => $maxTerjual,
            'transaksi'    => $transaksi,
            'kasirList'    => $kasirList,
            'metodeList'   => Transaction::METODE,
            'statusList'   => Transaction::STATUS,
        ]);
    }

    // Download laporan Excel. Filter ikut terbawa bila ada.
    public function export(Request $request)
    {
        $request->validate([
            'jenis' => [
                'required',
                Rule::in([
                    'lengkap',
                    'ringkasan',
                    'transaksi',
                    'produk',
                    'metode',
                    'lunas',
                    'batal',
                ]),
            ],
        ]);

        [$dari, $sampai] = $this->periode($request);

        $jenis = $request->jenis;

        // Filter khusus status
        if ($jenis === 'lunas' || $jenis === 'batal') {
            $request->merge(['status' => $jenis]);
        }

        // Ambil data transaksi sesuai filter
        $transaksi = $this->daftar($request, $dari, $sampai)
            ->with(['kasir', 'items'])
            ->get();

        // Data yang dihitung sebagai pendapatan hanya transaksi lunas
        $lunas = $transaksi->where('status', 'lunas');

        $pendapatan = (float) $lunas->sum('total');
        $jumlah = $lunas->count();

        $pcs = $lunas->sum(function ($t) {
            return $t->items->sum('jumlah');
        });

        $rata = $jumlah ? $pendapatan / $jumlah : 0;

        // Statistik metode pembayaran
        $metode = collect(Transaction::METODE)->map(function ($nama) use ($lunas) {
            $data = $lunas->where('metode', $nama);

            return [
                'nama' => $nama,
                'jumlah' => $data->count(),
                'pendapatan' => $data->sum('total'),
                'persen' => $lunas->count()
                    ? round($data->count() / $lunas->count() * 100, 1)
                    : 0,
            ];
        });

        $spreadsheet = new Spreadsheet();

        // Warna identitas Toko Asyfa
        $pink = 'D0668A';
        $pinkMuda = 'FCEAF0';
        $putih = 'FFFFFF';

        // Fungsi format judul setiap sheet
        $formatJudul = function (
            Worksheet $sheet,
            string $judul,
            string $subjudul,
            string $akhirKolom
        ) use ($pink, $putih) {
            $sheet->mergeCells("A1:{$akhirKolom}1");
            $sheet->setCellValue('A1', 'TOKO ASYFA');

            $sheet->mergeCells("A2:{$akhirKolom}2");
            $sheet->setCellValue("A2", $judul);

            $sheet->mergeCells("A3:{$akhirKolom}3");
            $sheet->setCellValue("A3", $subjudul);

            $sheet->getStyle("A1:{$akhirKolom}1")->applyFromArray([
                'font' => [
                    'bold' => true,
                    'size' => 20,
                    'color' => ['rgb' => $pink],
                ],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                ],
            ]);

            $sheet->getStyle("A2:{$akhirKolom}2")->applyFromArray([
                'font' => [
                    'bold' => true,
                    'size' => 14,
                    'color' => ['rgb' => $pink],
                ],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                ],
            ]);

            $sheet->getStyle("A3:{$akhirKolom}3")->applyFromArray([
                'font' => [
                    'size' => 10,
                    'italic' => true,
                    'color' => ['rgb' => '777777'],
                ],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                ],
            ]);

            $sheet->getRowDimension(1)->setRowHeight(32);
            $sheet->getRowDimension(2)->setRowHeight(25);
            $sheet->getRowDimension(3)->setRowHeight(22);

            // Tambahkan logo jika file tersedia
            $logo = public_path('images/logo.png');

            if (file_exists($logo)) {
                $drawing = new Drawing();
                $drawing->setName('Logo Toko Asyfa');
                $drawing->setPath($logo);
                $drawing->setHeight(55);
                $drawing->setCoordinates('A1');
                $drawing->setOffsetX(8);
                $drawing->setOffsetY(3);
                $drawing->setWorksheet($sheet);
            }
        };

        // Format header tabel
        $formatHeader = function (
            Worksheet $sheet,
            string $range
        ) use ($pink, $putih) {
            $sheet->getStyle($range)->applyFromArray([
                'font' => [
                    'bold' => true,
                    'color' => ['rgb' => $putih],
                    'size' => 10,
                ],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => $pink],
                ],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical' => Alignment::VERTICAL_CENTER,
                    'wrapText' => true,
                ],
            ]);
        };

        // Format umum tabel
        $formatTabel = function (
            Worksheet $sheet,
            string $range
        ) {
            $sheet->getStyle($range)->applyFromArray([
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_HAIR,
                        'color' => ['rgb' => 'EAD5DE'],
                    ],
                ],
                'alignment' => [
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
            ]);

            $sheet->setAutoFilter($range);
        };

        $formatRupiah = '"Rp" #,##0;[Red]-"Rp" #,##0';
        $subjudul = 'Periode: ' . $dari->format('d/m/Y')
            . ' - ' . $sampai->format('d/m/Y');

        // ==========================================
        // SHEET 1: DASHBOARD / RINGKASAN
        // ==========================================

        $buatDashboard = function () use (
            $spreadsheet, $formatJudul, $pink, $pinkMuda,
            $putih, $pendapatan, $jumlah, $pcs, $rata,
            $transaksi, $metode, $dari, $sampai, $formatRupiah,
        ) {
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Dashboard');

            $formatJudul(
                $sheet,
                'DASHBOARD LAPORAN PENJUALAN',
                'Periode: ' . $dari->format('d/m/Y') . ' - ' . $sampai->format('d/m/Y'),
                'H'
            );

            // Kartu ringkasan
            $kartu = [
                ['A5:B5', 'A6:B7', 'TOTAL PENDAPATAN', $pendapatan, true],
                ['C5:D5', 'C6:D7', 'JUMLAH TRANSAKSI', $jumlah, false],
                ['E5:F5', 'E6:F7', 'PRODUK TERJUAL', $pcs, false],
                ['G5:H5', 'G6:H7', 'RATA-RATA TRANSAKSI', $rata, true],
            ];

            foreach ($kartu as [$header, $nilai, $label, $value, $rupiah]) {
                $sheet->mergeCells($header);
                $sheet->mergeCells($nilai);

                $sheet->setCellValue(explode(':', $header)[0], $label);
                $sheet->setCellValue(explode(':', $nilai)[0], $value);

                $sheet->getStyle($header)->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => $pink]],
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => $pinkMuda],
                    ],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                ]);

                $sheet->getStyle($nilai)->applyFromArray([
                    'font' => [
                        'bold' => true,
                        'size' => 15,
                        'color' => ['rgb' => $pink],
                    ],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
                ]);

                if ($rupiah) {
                    $sheet->getStyle($nilai)->getNumberFormat()
                        ->setFormatCode('"Rp" #,##0');
                }
            }

            $sheet->getRowDimension(5)->setRowHeight(25);
            $sheet->getRowDimension(6)->setRowHeight(24);
            $sheet->getRowDimension(7)->setRowHeight(20);

            // Statistik status transaksi
            $sheet->setCellValue('A10', 'STATISTIK TRANSAKSI');
            $sheet->mergeCells('A10:C10');

            $sheet->fromArray(
                [['Status', 'Jumlah', 'Total Nilai']],
                null,
                'A11'
            );

            $statusRows = [];

            foreach (Transaction::STATUS as $key => $label) {
                $data = $transaksi->where('status', $key);

                $statusRows[] = [
                    $label,
                    $data->count(),
                    $data->sum('total'),
                ];
            }

            if ($statusRows) {
                $sheet->fromArray($statusRows, null, 'A12');
            }

            // Metode pembayaran
            $sheet->setCellValue('E10', 'METODE PEMBAYARAN');
            $sheet->mergeCells('E10:H10');

            $sheet->fromArray(
                [['Metode', 'Transaksi', 'Pendapatan', 'Persentase']],
                null,
                'E11'
            );

            $metodeRows = $metode->map(fn ($m) => [
                $m['nama'],
                $m['jumlah'],
                $m['pendapatan'],
                $m['persen'] / 100,
            ])->all();

            $sheet->fromArray($metodeRows, null, 'E12');

            $sheet->getStyle('A10:H10')->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => $pink]],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => $pinkMuda],
                ],
            ]);

            $sheet->getStyle('A11:C11')->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => $putih]],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => $pink],
                ],
            ]);

            $sheet->getStyle('E11:H11')->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => $putih]],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => $pink],
                ],
            ]);

            $sheet->getStyle('C12:C20')->getNumberFormat()
                ->setFormatCode($formatRupiah);

            $sheet->getStyle('G12:G20')->getNumberFormat()
                ->setFormatCode($formatRupiah);

            $sheet->getStyle('H12:H20')->getNumberFormat()
                ->setFormatCode('0.0%');

            foreach (range('A', 'H') as $col) {
                $sheet->getColumnDimension($col)->setAutoSize(true);
            }

            $sheet->freezePane('A11');
        };

        // ==========================================
        // SHEET 2: DATA TRANSAKSI
        // ==========================================

        $buatTransaksi = function () use (
            $spreadsheet, $formatJudul, $formatHeader,
            $formatTabel, $transaksi, $subjudul, $formatRupiah
        ) {
            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle('Data Transaksi');

            $formatJudul($sheet, 'DATA TRANSAKSI PENJUALAN', $subjudul, 'I');

            $header = [
                'No', 'Tanggal', 'Kode Transaksi', 'Nama Barang',
                'Jumlah', 'Total', 'Kasir', 'Metode Pembayaran', 'Status',
            ];

            $sheet->fromArray([$header], null, 'A5');
            $formatHeader($sheet, 'A5:I5');

            $rows = [];

            foreach ($transaksi as $t) {
                $barang = $t->items->map(
                    fn ($i) => $i->nama_produk . ' x' . $i->jumlah
                )->implode(', ');

                $rows[] = [
                    count($rows) + 1,
                    $t->tanggal->format('d/m/Y H:i'),
                    $t->kode,
                    $barang,
                    $t->items->sum('jumlah'),
                    $t->total,
                    $t->kasir->name ?? '-',
                    $t->metode,
                    ucfirst($t->status),
                ];
            }

            if ($rows) {
                $sheet->fromArray($rows, null, 'A6');
                $last = count($rows) + 5;

                $formatTabel($sheet, "A5:I{$last}");

                $sheet->getStyle("F6:F{$last}")
                    ->getNumberFormat()->setFormatCode($formatRupiah);
            }

            foreach (range('A', 'I') as $col) {
                $sheet->getColumnDimension($col)->setAutoSize(true);
            }

            $sheet->getColumnDimension('D')->setWidth(40);
            $sheet->getStyle('D6:D' . max(6, count($rows) + 5))
                ->getAlignment()->setWrapText(true);

            $sheet->freezePane('A6');
        };

        // ==========================================
        // SHEET 3: DETAIL PRODUK
        // ==========================================

        $buatProduk = function () use (
            $spreadsheet, $formatJudul, $formatHeader,
            $formatTabel, $lunas, $subjudul, $formatRupiah
        ) {
            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle('Detail Produk');

            $formatJudul($sheet, 'DETAIL PRODUK TERJUAL', $subjudul, 'F');

            $sheet->fromArray([[
                'No', 'Nama Produk', 'Jumlah Terjual',
                'Harga Rata-rata', 'Total Penjualan', 'Keterangan',
            ]], null, 'A5');

            $formatHeader($sheet, 'A5:F5');

            $items = $lunas->flatMap(fn ($t) => $t->items)
                ->groupBy('nama_produk')
                ->sortKeys();

            $rows = [];

            foreach ($items as $nama => $data) {
                $qty = $data->sum('jumlah');
                $subtotal = $data->sum('subtotal');

                $rows[] = [
                    count($rows) + 1,
                    $nama,
                    $qty,
                    $qty ? $subtotal / $qty : 0,
                    $subtotal,
                    'Terjual',
                ];
            }

            if ($rows) {
                $sheet->fromArray($rows, null, 'A6');

                $last = count($rows) + 5;
                $formatTabel($sheet, "A5:F{$last}");

                $sheet->getStyle("D6:E{$last}")
                    ->getNumberFormat()->setFormatCode($formatRupiah);
            }

            foreach (range('A', 'F') as $col) {
                $sheet->getColumnDimension($col)->setAutoSize(true);
            }

            $sheet->freezePane('A6');
        };

        // ==========================================
        // SHEET 4: METODE PEMBAYARAN
        // ==========================================

        $buatMetode = function () use (
            $spreadsheet, $formatJudul, $formatHeader,
            $formatTabel, $metode, $subjudul, $formatRupiah
        ) {
            $sheet = $spreadsheet->createSheet();
            $sheet->setTitle('Metode Pembayaran');

            $formatJudul($sheet, 'STATISTIK METODE PEMBAYARAN', $subjudul, 'D');

            $sheet->fromArray([[
                'Metode Pembayaran', 'Jumlah Transaksi',
                'Total Pendapatan', 'Persentase',
            ]], null, 'A5');

            $formatHeader($sheet, 'A5:D5');

            $rows = $metode->map(fn ($m) => [
                $m['nama'],
                $m['jumlah'],
                $m['pendapatan'],
                $m['persen'] / 100,
            ])->all();

            if ($rows) {
                $sheet->fromArray($rows, null, 'A6');

                $last = count($rows) + 5;
                $formatTabel($sheet, "A5:D{$last}");

                $sheet->getStyle("C6:C{$last}")
                    ->getNumberFormat()->setFormatCode($formatRupiah);

                $sheet->getStyle("D6:D{$last}")
                    ->getNumberFormat()->setFormatCode('0.0%');
            }

            foreach (range('A', 'D') as $col) {
                $sheet->getColumnDimension($col)->setAutoSize(true);
            }

            $sheet->freezePane('A6');
        };

        // Tentukan sheet sesuai dropdown
        switch ($jenis) {
            case 'ringkasan':
                $buatDashboard();
                break;

            case 'transaksi':
            case 'lunas':
            case 'batal':
                $buatTransaksi();
                break;

            case 'produk':
                $buatProduk();
                break;

            case 'metode':
                $buatMetode();
                break;

            case 'lengkap':
            default:
                $buatDashboard();
                $buatTransaksi();
                $buatProduk();
                $buatMetode();
                break;
        }
        
        // Aktifkan sheet pertama
        $spreadsheet->setActiveSheetIndex(0);

        // Nama file
        $namaFile = 'Laporan-Penjualan-Toko-Asyfa-'
            . $dari->format('Y-m-d') . '_'
            . $sampai->format('Y-m-d') . '.xlsx';

        // ========================================
        // GENERATE FILE EXCEL
        // ========================================

        $writer = new Xlsx($spreadsheet);

        // Simpan ke direktori sementara
        $folderTemp = storage_path('app/temp');

        if (!is_dir($folderTemp)) {
            mkdir($folderTemp, 0755, true);
        }

        $tempFile = $folderTemp . DIRECTORY_SEPARATOR
            . uniqid('asyfa_laporan_', true) . '.xlsx';

        try {
            $writer->save($tempFile);

            if (!file_exists($tempFile) || filesize($tempFile) === 0) {
                throw new \RuntimeException('File Excel gagal dibuat.');
            }
        } catch (\Throwable $e) {
            if (file_exists($tempFile)) {
                unlink($tempFile);
            }

            throw $e;
        }

        // Lepaskan objek spreadsheet
        $spreadsheet->disconnectWorksheets();

        // Bersihkan output buffer sebelum download
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        // Download file
        return response()->download(
            $tempFile,
            $namaFile,
            [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
            ]
        )->deleteFileAfterSend(true);
    }

    // Hanya owner (lihat routes)
    public function update(Request $request, Transaction $transaction)
    {
        $data = $request->validate([
            'metode' => ['required', Rule::in(Transaction::METODE)],
            'status' => ['required', Rule::in(array_keys(Transaction::STATUS))],
        ], [
            'metode.required' => 'Metode pembayaran wajib dipilih.',
            'status.required' => 'Status wajib dipilih.',
        ]);

        $transaction->update($data);

        return back()->with('success', "Transaksi {$transaction->kode} berhasil diperbarui.");
    }

    public function destroy(Transaction $transaction)
    {
        $kode = $transaction->kode;
        $transaction->items()->delete();
        $transaction->delete();

        return back()->with('success', "Transaksi {$kode} dihapus.");
    }

    // ---------- Helper ----------

    private function periode(Request $request): array
    {
        $sampai = $this->tanggal($request->input('sampai'), now());
        $dari   = $this->tanggal($request->input('dari'), now()->subDays(6));

        if ($dari->gt($sampai)) {
            [$dari, $sampai] = [$sampai, $dari];
        }
        if ($dari->diffInDays($sampai) > 365) {      // batasi maksimal 1 tahun
            $dari = $sampai->copy()->subDays(365);
        }

        return [$dari, $sampai];
    }

    private function tanggal(?string $nilai, Carbon $default): Carbon
    {
        try {
            return $nilai
                ? Carbon::createFromFormat('Y-m-d', $nilai)->startOfDay()
                : $default->copy()->startOfDay();
        } catch (\Throwable $e) {
            return $default->copy()->startOfDay();
        }
    }

    private function ringkasan(Carbon $dari, Carbon $sampai): array
    {
        $base = fn () => Transaction::lunas()->periode($dari, $sampai);

        $pendapatan = (int) $base()->sum('total');
        $jumlah     = (int) $base()->count();
        $pcs        = (int) TransactionItem::whereHas('transaction', fn ($q) => $q->lunas()->periode($dari, $sampai))->sum('jumlah');

        return [
            'pendapatan' => $pendapatan,
            'jumlah'     => $jumlah,
            'pcs'        => $pcs,
            'rata'       => $jumlah ? (int) round($pendapatan / $jumlah) : 0,
        ];
    }

    // Persentase perubahan; null bila periode sebelumnya kosong
    private function persen(int $sekarang, int $sebelumnya): ?int
    {
        if ($sebelumnya === 0) {
            return null;
        }
        return (int) round(($sekarang - $sebelumnya) / $sebelumnya * 100);
    }

    private function daftar(Request $request, Carbon $dari, Carbon $sampai)
    {
        $query = Transaction::with(['kasir', 'items.product'])->periode($dari, $sampai);

        if ($request->filled('q')) {
            $q = $request->q;
            $query->where(function ($w) use ($q) {
                $w->where('kode', 'like', "%{$q}%")
                  ->orWhereHas('items', fn ($i) => $i->where('nama_produk', 'like', "%{$q}%"))
                  ->orWhereHas('kasir', fn ($k) => $k->where('name', 'like', "%{$q}%"));
            });
        }
        if ($request->filled('kasir'))  $query->where('user_id', $request->kasir);
        if ($request->filled('status')) $query->where('status', $request->status);
        if ($request->filled('metode')) $query->where('metode', $request->metode);

        return $query->latest('tanggal')->latest('id');
    }
}