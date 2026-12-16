jQuery(function ($) {
    let timer, last = null, busy = false;
    function schedule() {
        clearTimeout(timer);
        timer = setTimeout(sync, 350);
    }
    function sync() {
        const field = $('#doit_ac_consent');
        if (!$('#billing_email').length || (doitAC.requireConsent && !field.length) || busy) return;
        const data = {action:'doit_ac_track', nonce:doitAC.nonce,
            email:$('#billing_email').val() || '',
            consent:field.prop('checked') ? '1' : '0'};
        const signature = JSON.stringify(data);
        if (signature === last) return;
        busy = true;
        $.post(doitAC.url,data).done(function (response) {
            if (response && response.success) last = signature;
        }).always(function () { busy = false; if (JSON.stringify({action:'doit_ac_track',nonce:doitAC.nonce,email:$('#billing_email').val() || '',consent:$('#doit_ac_consent').prop('checked') ? '1' : '0'}) !== signature) schedule(); });
    }
    $(document).on('input change', '#billing_email, #doit_ac_consent', schedule);
    $(document.body).on('updated_checkout', function () { last = null; schedule(); });
    schedule();
});