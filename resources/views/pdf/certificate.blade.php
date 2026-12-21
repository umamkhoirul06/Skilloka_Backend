<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Sertifikat - {{ $certificate->number }}</title>
    <style>
        @page {
            size: A4 landscape;
            margin: 18px;
        }
        * {
            box-sizing: border-box;
        }
        body {
            font-family: 'DejaVu Sans', sans-serif;
            margin: 0;
            padding: 0;
            color: #0f172a;
            background: #ffffff;
        }
        .outer-frame {
            border: 8px double #0f172a;
            padding: 14px;
            width: 100%;
            height: 706px;
        }
        .inner-frame {
            border: 2px solid #d97706;
            padding: 36px 48px;
            width: 100%;
            height: 100%;
            text-align: center;
            position: relative;
        }
        .brand-row {
            font-size: 11px;
            letter-spacing: 3px;
            font-weight: bold;
            color: #d97706;
            text-transform: uppercase;
            margin-bottom: 10px;
        }
        .lpk-top {
            color: #475569;
            letter-spacing: 1px;
        }
        h1.title {
            font-family: 'DejaVu Serif', serif;
            font-size: 38px;
            font-weight: bold;
            letter-spacing: 4px;
            color: #0f172a;
            margin: 6px 0 8px 0;
        }
        .reg-number {
            font-family: 'DejaVu Sans Mono', monospace;
            font-size: 11px;
            letter-spacing: 2px;
            color: #64748b;
            text-transform: uppercase;
            margin-bottom: 26px;
        }
        .lead {
            font-family: 'DejaVu Serif', serif;
            font-style: italic;
            font-size: 15px;
            color: #475569;
            margin: 0 0 12px 0;
        }
        .recipient {
            font-size: 30px;
            font-weight: bold;
            color: #0f172a;
            letter-spacing: 1px;
            padding-bottom: 8px;
            border-bottom: 2px solid #d97706;
            display: inline-block;
            min-width: 380px;
            margin-bottom: 20px;
        }
        .desc {
            font-size: 13px;
            color: #334155;
            line-height: 1.6;
            max-width: 660px;
            margin: 0 auto 14px auto;
        }
        .course-box {
            display: inline-block;
            background-color: #f8fafc;
            border: 1px solid #cbd5e1;
            padding: 10px 28px;
            border-radius: 6px;
            font-family: 'DejaVu Serif', serif;
            font-size: 21px;
            font-weight: bold;
            color: #1e1b4b;
            margin-bottom: 14px;
        }
        .duration {
            font-size: 12px;
            color: #64748b;
            margin-bottom: 34px;
        }
        table.footer {
            width: 100%;
            border-top: 1px solid #cbd5e1;
            padding-top: 18px;
            margin-top: 24px;
            border-collapse: collapse;
        }
        table.footer td {
            vertical-align: bottom;
            padding-top: 16px;
        }
        .footer-left {
            width: 34%;
            text-align: left;
            font-size: 11px;
            color: #475569;
            line-height: 1.7;
        }
        .footer-center {
            width: 32%;
            text-align: center;
        }
        .stamp {
            display: inline-block;
            border: 2px solid #059669;
            border-radius: 40px;
            width: 78px;
            height: 78px;
            padding-top: 22px;
            font-size: 9px;
            font-weight: bold;
            color: #059669;
            line-height: 1.3;
        }
        .stamp-label {
            font-size: 9px;
            color: #64748b;
            text-transform: uppercase;
            margin-top: 4px;
            font-weight: bold;
        }
        .footer-right {
            width: 34%;
            text-align: right;
            font-size: 11px;
            color: #475569;
        }
        .sig-name {
            font-family: 'DejaVu Serif', serif;
            font-style: italic;
            font-size: 16px;
            font-weight: bold;
            color: #0f172a;
            margin: 18px 0 6px 0;
        }
        .sig-line {
            border-top: 1px solid #94a3b8;
            display: inline-block;
            padding-top: 4px;
            font-weight: bold;
            color: #0f172a;
        }
        .uuid-note {
            font-family: 'DejaVu Sans Mono', monospace;
            font-size: 9px;
            color: #94a3b8;
            margin-top: 4px;
        }
    </style>
</head>
<body>
    @php
        $lpkName = $certificate->course->lpk->name ?? 'Lembaga Pelatihan Kerja';
        $courseTitle = $certificate->course->title ?? 'Pelatihan Kejuruan';
        $durationHours = $certificate->course->duration_hours ?? '-';
        $issueFormatted = $certificate->issue_date
            ? \Carbon\Carbon::parse($certificate->issue_date)->translatedFormat('d F Y')
            : now()->translatedFormat('d F Y');
        $expiryFormatted = $certificate->expiry_date
            ? \Carbon\Carbon::parse($certificate->expiry_date)->translatedFormat('d F Y')
            : null;
    @endphp
    <div class="outer-frame">
        <div class="inner-frame">
            <div class="brand-row">
                Skilloka Competency Platform &bull;
                <span class="lpk-top">{{ $lpkName }}</span>
            </div>

            <h1 class="title">SERTIFIKAT KELULUSAN</h1>
            <div class="reg-number">Nomor Registrasi: {{ $certificate->number }}</div>

            <p class="lead">Sertifikat ini dengan bangga diberikan kepada:</p>

            <div class="recipient">{{ strtoupper($certificate->user->name ?? 'Peserta Pelatihan') }}</div>

            <p class="desc">
                Telah berhasil menyelesaikan seluruh rangkaian materi, praktik kerja, dan evaluasi kompetensi
                pada program pelatihan kejuruan:
            </p>

            <div class="course-box">{{ $courseTitle }}</div>

            <div class="duration">
                Diselenggarakan oleh <strong>{{ $lpkName }}</strong>
                &bull; Total beban pelatihan <strong>{{ $durationHours }} Jam Pelajaran</strong>
            </div>

            <table class="footer">
                <tr>
                    <td class="footer-left">
                        <div>Tanggal Terbit: <strong>{{ $issueFormatted }}</strong></div>
                        <div>
                            Masa Berlaku:
                            @if($expiryFormatted)
                                <strong>{{ $expiryFormatted }}</strong>
                            @else
                                <strong style="color: #047857;">Seumur Hidup</strong>
                            @endif
                        </div>
                        <div class="uuid-note">ID: {{ substr($certificate->id, 0, 18) }}</div>
                    </td>
                    <td class="footer-center">
                        <div class="stamp">VERIFIED<br>SKILLOKA</div>
                        <div class="stamp-label">Tervalidasi Digital</div>
                    </td>
                    <td class="footer-right">
                        <div>Direktur / Pimpinan LPK</div>
                        <div class="sig-name">{{ $lpkName }}</div>
                        <div class="sig-line">Penanggung Jawab Lembaga</div>
                    </td>
                </tr>
            </table>
        </div>
    </div>
</body>
</html>
