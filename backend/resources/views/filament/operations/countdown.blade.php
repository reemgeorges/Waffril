{{-- A running clock to (or since) $at. The server's remaining seconds start it,
     so a wrong browser clock does not matter; it restarts only when $at changes.
     $at: Carbon · $late: text when the time has passed · $up: count since $at --}}
@php($up = $up ?? false)
@php($seconds = $up ? (int) $at->diffInSeconds(now(), false) : (int) now()->diffInSeconds($at, false))
<span wire:key="clock-{{ $id ?? '' }}-{{ $at->getTimestamp() }}-{{ $up ? 'up' : 'down' }}" class="wf-clock wf-num" dir="ltr"
    x-data="{ end: Date.now() + {{ $seconds }} * 1000, start: Date.now() - {{ $seconds }} * 1000, now: Date.now(), up: @js($up), timer: null,
        get left() { return Math.round((this.up ? this.now - this.start : this.end - this.now) / 1000) },
        get text() { const s = Math.abs(this.left), h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60), p = (n) => String(n).padStart(2, '0');
            return (this.left < 0 ? '−' : '') + (h ? h + ':' + p(m) : m) + ':' + p(s % 60) },
        init() { this.timer = setInterval(() => this.now = Date.now(), 1000) }, destroy() { clearInterval(this.timer) } }"
    x-bind:data-late="! up && left < 0 ? 'yes' : 'no'" x-text="text">{{ $seconds < 0 ? '−' : '' }}{{ gmdate(abs($seconds) >= 3600 ? 'G:i:s' : 'i:s', abs($seconds)) }}</span>
