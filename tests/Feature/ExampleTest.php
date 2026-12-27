<?php

test('the dashboard requires OTP verification', function () {
    $this->get('/')->assertRedirect(route('otp.form'));
});
