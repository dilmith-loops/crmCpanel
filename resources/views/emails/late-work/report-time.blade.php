<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $inHours ? 'Your Late Work Recovery' : 'Your Next-Day Reporting Time' }}</title>
</head>
@php
    $labelStyle = 'padding: 6px 0; font-size: 12px; font-weight: 700; color: #5d6375; text-transform: uppercase; width: 42%;';
    $valueStyle = 'padding: 6px 0; font-size: 14px; color: #1a1e2c;';
@endphp
<body style="font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif; background-color: #f4f5f8; margin: 0; padding: 20px; color: #1a1e2c;">
    <table width="100%" cellpadding="0" cellspacing="0" style="max-width: 600px; margin: 0 auto; background-color: #ffffff; border-radius: 14px; overflow: hidden; border: 1px solid #d9dce5;">
        <tr>
            <td style="background-color: #173528; padding: 28px 24px;">
                <h1 style="color: #ffffff; margin: 0; font-size: 22px; font-weight: 700;">
                    @if($inHours)
                        {{ $isUpdate ? 'Your Late Work Recovery Has Changed' : 'Your Late Work Recovery' }}
                    @else
                        {{ $isUpdate ? 'Your Reporting Time Has Changed' : 'Your Next-Day Reporting Time' }}
                    @endif
                </h1>
                <p style="color: #dfe9e4; margin: 4px 0 0 0; font-size: 13px;">Ref: {{ $req->reference_number }}</p>
            </td>
        </tr>
        <tr>
            <td style="padding: 28px 24px;">
                <p style="font-size: 15px; font-weight: 600; margin-top: 0;">Hi {{ $staffName }},</p>
                <p style="font-size: 14px; color: #5d6375; line-height: 1.6;">
                    Your approved late work on <strong>{{ $req->date->format('D, d M Y') }}</strong> has been checked against your fingerprint records.
                    @if($leftEarly)
                        You clocked out earlier than your requested finish time, so your {{ $inHours ? 'recovery' : 'reporting time' }} is based on when you actually left.
                    @endif
                    @if($isUpdate)
                        A different clock-out time was recorded, so this replaces the {{ $inHours ? 'recovery' : 'reporting time' }} we sent earlier.
                    @endif
                </p>

                <div style="background: #ddf1e6; border-left: 4px solid #1f7a4d; padding: 16px; margin: 20px 0; border-radius: 6px;">
                    <span style="display: block; font-size: 12px; font-weight: 700; color: #1f7a4d; text-transform: uppercase; margin-bottom: 4px;">
                        {{ $inHours ? 'Late work recovery' : ($isLeave ? 'Entitlement' : 'Report to work by') }}
                    </span>
                    <strong style="font-size: 22px;">{{ $recovery }}</strong>
                    <span style="font-size: 14px; color: #5d6375;">{{ $inHours ? 'for ' . $req->date->format('D, d M Y') : 'on ' . $day }}</span>
                </div>

                <table width="100%" cellpadding="0" cellspacing="0" style="background-color: #eceef3; border-radius: 10px; padding: 18px; margin-bottom: 22px; border: 1px solid #d9dce5;">
                    <tr>
                        <td style="{{ $labelStyle }}">Actual clock-in</td>
                        <td style="{{ $valueStyle }}">{{ $clockIn }}</td>
                    </tr>
                    <tr>
                        <td style="{{ $labelStyle }}">Actual clock-out</td>
                        <td style="{{ $valueStyle }}"><strong>{{ $clockOut }}</strong></td>
                    </tr>
                    <tr>
                        <td style="{{ $labelStyle }}">Requested finish</td>
                        <td style="{{ $valueStyle }}">{{ date('g:i A', strtotime($req->finish_time)) }}</td>
                    </tr>
                    <tr>
                        <td style="{{ $labelStyle }}">Policy bracket</td>
                        <td style="{{ $valueStyle }}">{{ $report['policy'] }}</td>
                    </tr>
                </table>

                <p style="font-size: 13px; color: #5d6375; line-height: 1.6;">
                    This is based on your actual clock-out, and replaces any estimate shown when your request was submitted or approved.
                    @if($report['key'] !== 'normal')
                        A Duty Leave entry approved by your HOD is still required.
                    @endif
                </p>

                <p style="text-align: center; margin: 24px 0 0 0;">
                    <a href="{{ $viewUrl }}" style="display: inline-block; background-color: #1a1e2c; color: #ffffff; font-size: 14px; font-weight: 700; text-decoration: none; padding: 12px 28px; border-radius: 8px;">View in My Requests</a>
                </p>
            </td>
        </tr>
        <tr>
            <td style="background-color: #eceef3; padding: 18px 24px; text-align: center; border-top: 1px solid #d9dce5; font-size: 12px; color: #5d6375;">
                &copy; {{ date('Y') }} Loops Integrated · Late &amp; Weekend Work System
            </td>
        </tr>
    </table>
</body>
</html>
