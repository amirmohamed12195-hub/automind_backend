@php
    $date = fn ($value) => !$value ? '—' : (is_numeric($value)
        ? \Carbon\CarbonImmutable::createFromTimestampUTC($value)
        : \Carbon\CarbonImmutable::parse($value, 'UTC'))->tz('Africa/Cairo')->format('d M Y · H:i');
    $account = fn ($id) => $id ? ($users->get($id) ?: 'Account').' · #'.substr($id, -6) : 'Unlinked';
@endphp
<div class="bm-strip">
    <strong class="{{ count($issues) ? 'bm-red' : 'bm-good' }}">● {{ count($issues) ? count($issues).' open '.\Illuminate\Support\Str::plural('alert',count($issues)) : 'No open alerts' }}</strong>
    <span>Last sweep {{ $date($tick) }} · Cairo</span>
    <span>Queue {{ $depth }} waiting · {{ $failed }} failed</span>
    <button type="button" data-admin-view="billing">Billing settings ↗</button>
</div>
<div class="bm-grid">
    @foreach ([['Access mismatches',$missing,'Missing or incomplete grants'],['Active subscriptions',$active,'Verified and available now'],['Kashier paid',$paid,'Live orders · all time'],['Kashier pending',$pending,$expired.' expired sessions']] as [$label,$number,$hint])
        <article><span>{{ $label }}</span><strong @class(['bm-red'=>$loop->first && $number])>{{ number_format($number) }}</strong><small>{{ $hint }}</small></article>
    @endforeach
</div>
<article class="bm-panel">
    <h3>Needs attention <small>Live checks · {{ $date(time()) }}</small></h3>
    @forelse ($issues as $key => $issue)
        <div class="bm-case">
            <b class="{{ $issue['severity']==='critical' ? 'bm-red' : 'bm-warn' }}">{{ strtoupper($issue['severity']) }}</b>
            <div><strong>{{ $issue['title'] }}</strong> @if($issue['user']) · {{ $account($issue['user']) }} @endif
                <small>{{ $issue['detail'] }}</small>
                <small>{{ $key }} · {{ isset($history['open'][$key]) ? 'First seen '.$date($history['open'][$key]['start']) : 'Just detected' }}</small>
            </div>
        </div>
    @empty
        <p class="bm-good">✓ No unresolved mismatches in the records checked.</p>
    @endforelse
    <p>Checks use AutoMind’s latest store verification and live-mode Kashier records. An overdue renewal needs provider confirmation.</p>
</article>
<article class="bm-panel">
    <h3>Subscription access <small>Latest 20 current or scheduled terms</small></h3>
    <div class="bm-scroll"><table><thead><tr><th>Account</th><th>Provider · product</th><th>Access</th><th>Ends</th><th>Verified</th></tr></thead><tbody>
    @forelse($recent as [$id,$label,$expiry,$verified,$state])
        <tr><td>{{ $account($id) }}</td><td>{{ $label }}</td><td class="{{ $state==='Review'?'bm-red':'bm-good' }}">{{ $state }}</td><td>{{ $date($expiry) }}</td><td>{{ $date($verified) }}</td></tr>
    @empty
        <tr><td colspan="5">No current subscriptions.</td></tr>
    @endforelse
    </tbody></table></div>
</article>
<article class="bm-panel">
    <h3>Store purchases <small>Latest verified state per record · up to 20 records</small></h3>
    <div class="bm-scroll"><table><thead><tr><th>Account</th><th>Store</th><th>Product</th><th>State</th><th>Verified</th></tr></thead><tbody>
    @forelse($transactions as $purchase)
        <tr><td>{{ $account($purchase->user_id) }}</td><td>{{ ucfirst($purchase->platform) }}</td><td>{{ $purchase->product_id }}</td><td>{{ ucfirst($purchase->state) }}</td><td>{{ $date($purchase->last_verified_at) }}</td></tr>
    @empty
        <tr><td colspan="5">No live store purchases.</td></tr>
    @endforelse
    </tbody></table></div>
</article>
<article class="bm-panel">
    <h3>Kashier payments <small>Latest 20 live orders · amounts shown are order values</small></h3>
    <div class="bm-scroll"><table><thead><tr><th>Account</th><th>Order</th><th>Plan</th><th>Amount</th><th>Status</th><th>Created</th></tr></thead><tbody>
    @forelse ($orders as $o)
        <tr><td>{{ $account($o->user_id) }}</td><td>#{{ substr($o->id,-8) }}</td><td>{{ $o->plan_code }}</td><td>{{ number_format($o->amount_minor/100,2) }} {{ $o->currency }}</td><td>{{ ucfirst($o->status) }}</td><td>{{ $date($o->created_at) }}</td></tr>
    @empty
        <tr><td colspan="6">No live orders.</td></tr>
    @endforelse
    </tbody></table></div>
</article>
<article class="bm-panel">
    <h3>Resolved alerts <small>Last 50 · automatically closed after a clean check</small></h3>
    @forelse($history['closed'] as $item)
        <p><strong>{{ $item['title'] }} · {{ $item['ref'] }}</strong> &nbsp; {{ $date($item['start']) }} → {{ $date($item['end']) }}</p>
    @empty
        <p>No resolved incidents recorded yet.</p>
    @endforelse
</article>
