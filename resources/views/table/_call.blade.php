{{--
    A hand raised from the table: "Call a waiter" and "Ask for the bill".

    Two plain forms, so it works with no JavaScript; the answer comes back as the usual flash above. Nothing here
    names the table - the guest's own sitting (their cookie) decides which one rings. See TableCallController.
--}}
<section class="t-call" aria-label="Need something?">
    <form method="POST" action="{{ route('table.call') }}">
        @csrf
        <input type="hidden" name="kind" value="waiter">
        <button type="submit" class="t-call-btn">🙋 Call a waiter</button>
    </form>
    @if ($withBill ?? true)
        <form method="POST" action="{{ route('table.call') }}">
            @csrf
            <input type="hidden" name="kind" value="bill">
            <button type="submit" class="t-call-btn">🧾 Ask for the bill</button>
        </form>
    @endif
</section>
