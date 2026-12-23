```php
@php
    $rp = fn ($n) => 'Rp ' . number_format($n, 0, ',', '.');

    $subtotal = $t->subtotal ?: $t->items->sum('subtotal');
    $diskon   = $t->diskon_nominal ?? 0;
    $bayar    = $t->bayar ?: $t->total;
    $kembali  = $t->kembali ?? 0;
@endphp

<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Struk {{ $t->kode }} - Toko Asyfa</title>

    <style>
        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            background: #f7edf1;
            font-family: 'Courier New', monospace;
            font-size: 11px;
            color: #333;
        }

        /* Tombol aksi */
        .aksi {
            width: 302px;
            margin: 20px auto 12px;
            display: flex;
            gap: 8px;
        }

        .aksi button {
            flex: 1;
            padding: 11px;
            border: none;
            border-radius: 7px;
            font-family: Arial, sans-serif;
            font-size: 13px;
            font-weight: bold;
            cursor: pointer;
        }

        .btn-p {
            background: #d0668a;
            color: white;
        }

        .btn-t {
            background: white;
            color: #555;
            border: 1px solid #e5cbd5 !important;
        }

        /* Kertas struk */
        .struk {
            width: 302px;
            margin: 0 auto 25px;
            padding: 20px 15px;
            background: white;
            box-shadow: 0 4px 18px rgba(100, 40, 60, .10);
        }

        .center {
            text-align: center;
        }

        /* Logo */
        .logo-wrapper {
            margin-bottom: 8px;
        }

        .logo {
            width: 75px;
            height: 75px;
            object-fit: contain;
            display: block;
            margin: 0 auto;
        }

        .toko {
            font-size: 20px;
            font-weight: bold;
            color: #c45178;
            letter-spacing: 1px;
            margin-bottom: 5px;
        }

        .tagline {
            font-size: 10px;
            color: #b46b83;
            letter-spacing: 1px;
            margin-bottom: 8px;
        }

        .kecil {
            font-size: 10px;
            color: #666;
            line-height: 1.5;
        }

        .garis {
            border-top: 1px dashed #d7a4b6;
            margin: 12px 0;
        }

        .garis-solid {
            border-top: 1px solid #e9d4dc;
            margin: 9px 0;
        }

        .row {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 8px;
            margin-bottom: 5px;
            line-height: 1.4;
        }

        .row span:last-child {
            text-align: right;
            overflow-wrap: anywhere;
        }

        .label {
            color: #777;
        }

        .item {
            margin-bottom: 10px;
        }

        .item .nama {
            font-weight: bold;
            color: #333;
            margin-bottom: 4px;
            overflow-wrap: anywhere;
        }

        .item .detail {
            color: #777;
            font-size: 10px;
        }

        .section-title {
            font-size: 10px;
            font-weight: bold;
            color: #bd587c;
            letter-spacing: 1px;
            margin-bottom: 9px;
        }

        /* Ringkasan */
        .total-box {
            background: #fff4f7;
            border: 1px solid #f2dce4;
            border-radius: 7px;
            padding: 10px;
            margin: 9px 0;
        }

        .total {
            color: #c45178;
            font-size: 14px;
            font-weight: bold;
            margin: 0;
        }

        .total span:last-child {
            font-size: 14px;
        }

        .status {
            font-weight: bold;
            color: #c45178;
        }

        .terima {
            margin-top: 17px;
            text-align: center;
        }

        .terima .ucapan {
            color: #c45178;
            font-weight: bold;
            font-size: 12px;
            margin-bottom: 5px;
        }

        .heart {
            color: #d0668a;
        }

        @page {
            size: 80mm auto;
            margin: 0;
        }

        @media print {
            body {
                background: white;
            }

            .aksi {
                display: none !important;
            }

            .struk {
                width: 100%;
                margin: 0;
                padding: 12px 10px;
                box-shadow: none;
            }

            .total-box {
                background: #fff4f7 !important;
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }

            .toko,
            .total,
            .section-title,
            .terima .ucapan {
                -webkit-print-color-adjust: exact;
                print-color-adjust: exact;
            }
        }
    </style>
</head>

<body>

    <div class="aksi">
        <button class="btn-p" onclick="window.print()">
            🖨 Cetak Struk
        </button>

        <button class="btn-t" onclick="window.close()">
            Tutup
        </button>
    </div>

    <div class="struk">

        {{-- HEADER TOKO --}}
        <div class="center">

            <div class="logo-wrapper">
                <img
                    src="{{ asset('images/logo.png') }}"
                    class="logo"
                    alt="Logo Toko Asyfa"
                >
            </div>

            <div class="toko">TOKO ASYFA</div>

            <div class="tagline">
                BEAUTY • CARE • CONFIDENCE
            </div>

            <div class="kecil">
                {!! nl2br(e($s['alamat'])) !!}
            </div>

            <div class="kecil">
                Telp: {{ $s['telepon'] }}
            </div>

        </div>

        <div class="garis"></div>

        {{-- INFORMASI TRANSAKSI --}}
        <div class="section-title">INFORMASI TRANSAKSI</div>

        <div class="row">
            <span class="label">No. Transaksi</span>
            <span>{{ $t->kode }}</span>
        </div>

        <div class="row">
            <span class="label">Tanggal</span>
            <span>{{ $t->tanggal->format('d/m/Y H:i') }}</span>
        </div>

        <div class="row">
            <span class="label">Kasir</span>
            <span>{{ $t->kasir->name ?? '-' }}</span>
        </div>

        <div class="garis"></div>

        {{-- DAFTAR PRODUK --}}
        <div class="section-title">DETAIL PEMBELIAN</div>

        @foreach ($t->items as $i)
            <div class="item">

                <div class="nama">
                    {{ $i->nama_produk }}
                </div>

                <div class="row detail">
                    <span>
                        {{ $i->jumlah }} x {{ number_format($i->harga, 0, ',', '.') }}
                    </span>

                    <span>
                        {{ $rp($i->subtotal) }}
                    </span>
                </div>

            </div>
        @endforeach

        <div class="garis"></div>

        {{-- RINGKASAN PEMBAYARAN --}}
        <div class="section-title">RINGKASAN PEMBAYARAN</div>

        <div class="row">
            <span class="label">Subtotal</span>
            <span>{{ $rp($subtotal) }}</span>
        </div>

        @if ($diskon > 0)
            <div class="row">
                <span class="label">
                    Diskon ({{ $t->diskon_persen }}%)
                </span>
                <span>-{{ $rp($diskon) }}</span>
            </div>
        @endif

        <div class="total-box">
            <div class="row total">
                <span>TOTAL</span>
                <span>{{ $rp($t->total) }}</span>
            </div>
        </div>

        {{-- PEMBAYARAN --}}
        <div class="section-title">INFORMASI PEMBAYARAN</div>

        <div class="row">
            <span class="label">Metode</span>
            <span>{{ $t->metode }}</span>
        </div>

        @if ($t->metode === 'Tunai')
            <div class="row">
                <span class="label">Uang Diterima</span>
                <span>{{ $rp($bayar) }}</span>
            </div>

            <div class="row">
                <span class="label">Uang Kembali</span>
                <span>{{ $rp($kembali) }}</span>
            </div>
        @endif

        <div class="row">
            <span class="label">Status</span>
            <span class="status">
                {{ strtoupper($t->status) }}
            </span>
        </div>

        <div class="garis"></div>

        {{-- FOOTER --}}
        <div class="terima">

            <div class="ucapan">
                Terima Kasih Telah Berbelanja!
            </div>

            <div class="kecil">
                Semoga harimu secantik pilihanmu
            </div>

            <div class="kecil heart">
                ♥ Cantik Setiap Hari Bersama Asyfa ♥
            </div>

            <div class="garis-solid"></div>

            <div class="kecil">
                Barang yang sudah dibeli<br>
                tidak dapat ditukar.
            </div>

            <div class="kecil" style="margin-top: 10px;">
                *** STRUK PEMBELIAN ***
            </div>

        </div>

    </div>

    @if ($cetak)
        <script>
            window.addEventListener('load', () => {
                setTimeout(() => window.print(), 500);
            });
        </script>
    @endif

</body>
</html>
```