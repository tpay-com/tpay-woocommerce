import $ from "jquery";

$(document).ready(function () {
    const blikSection = document.querySelector('.payment-option-blik');
    const paymentButton = document.getElementById('payment-button');
    const blikCodeInput = document.getElementById('blik-code');
    const paymentsInputs = document.getElementsByName('payment');

    // The BLIK status is polled: one short request every POLL_INTERVAL ms, at most MAX_POLLS times.
    const POLL_INTERVAL = 3000;
    const MAX_POLLS = 30;
    let pollTimer = null;
    let polls = 0;

    checkOrder();
    setFormState(false);

    function post(paymentData) {
        paymentData.orderId = tpayThankYou.orderId;
        paymentData.orderKey = tpayThankYou.orderKey;
        paymentData.nonce = tpayThankYou.nonce;

        return fetch(tpayThankYou.url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded',
            },
            body: (new URLSearchParams(paymentData)).toString(),
        }).then(response => response.json());
    }

    function checkOrder() {
        polls = 0;
        poll();
    }

    function poll() {
        clearTimeout(pollTimer);
        polls++;

        post({action: 'tpay_blik0_transaction_status'})
            .then(data => {
                if (data.status === 'pending' && polls < MAX_POLLS) {
                    pollTimer = setTimeout(poll, POLL_INTERVAL);

                    return;
                }

                document.querySelector('.blik-waiting').style.display = 'none';

                if (data.status === 'correct') {
                    showConfirmation();
                } else {
                    showBlikError(data.attemptsLeft);
                }
            })
            .catch(function () {
                showBlikError(1);
            });
    }

    function showConfirmation() {
        document.querySelector('.payment-section').style.display = 'none';
        document.querySelector('.payment-confirmation-container').style.display = 'block';
    }

    function showBlikError(attemptsLeft) {
        document.querySelector('.blik-waiting').style.display = 'none';
        document.querySelector('.payment-section').style.display = 'block';
        document.querySelector('.transfer_payment').style.display = 'block';
        document.querySelector('.pay-button').style.display = 'block';

        if (attemptsLeft === 0) {
            document.querySelector('.blik_payment').style.display = 'none';
            document.querySelector('.blik-master-error').style.display = 'block';
            setFormState(false, true);

            return;
        }

        document.querySelector('.blik-code-section').style.display = 'block';
        blikSection.classList.add('with-error');
        blikSection.classList.remove('loading');
        setFormState(false, isBlik());
    }

    function setFormState(isLoading, forceDisabled) {
        if (isLoading) {
            paymentButton.classList.add('loading');
        } else {
            paymentButton.classList.remove('loading');
        }
        if (forceDisabled) {
            paymentButton.disabled = true;
        } else {
            paymentButton.disabled = isLoading;
        }
        paymentsInputs.forEach(function (input) {
            input.disabled = isLoading;
        });
    }

    function changePayButtonState() {
        paymentButton.disabled = isBlik() && getCleanBlikCode().length !== 6;
    }

    function onPaymentInputClick() {
        changePayButtonState();
    }

    function onBlikCodeKeyUp() {
        changePayButtonState();
        const valueAsArray = getCleanBlikCode().split('');
        if (valueAsArray.length > 3) {
            valueAsArray.splice(3, 0, ' ');
        }
        blikCodeInput.value = valueAsArray.join('');
    }

    function getCleanBlikCode() {
        return (blikCodeInput.value || '').replaceAll(/[^0-9]/g, '').substring(0,6);
    }

    function isBlik() {
        return getSelectedPayment() === 'blik';
    }

    function getSelectedPayment() {
        const elements = document.getElementsByName('payment');
        for (let i = 0, l = elements.length; i < l; i++) {
            if (elements[i].checked) {
                return elements[i].value;
            }
        }

        return null;
    }

    function pay() {
        if (isBlik()) {
            payBlik();
        } else {
            payTransfer();
        }
    }

    function payBlik() {
        blikSection.classList.add('loading');
        blikSection.classList.remove('with-error');
        document.querySelector('.blik-waiting').style.display = 'block';

        setFormState(true);

        post({action: 'tpay_blik0_repay', blikCode: getCleanBlikCode()})
            .then(data => {
                if (data.result === 'pending') {
                    checkOrder();

                    return;
                }

                showBlikError(data.result === 'limit' || data.result === 'not_allowed' ? 0 : data.attemptsLeft);
            })
            .catch(function () {
                showBlikError(1);
            });
    }

    function payTransfer() {
        setFormState(true);

        clearTimeout(pollTimer);

        post({action: 'tpay_pay_by_transfer'})
            .then(data => {
                if (data.status === 'correct' && typeof data.payment_url === 'string' && /^https:\/\//i.test(data.payment_url)) {
                    window.top.location.href = data.payment_url;
                } else {
                    setFormState(false, true);
                }
            })
            .catch(function () {
                setFormState(false);
            });
    }

    paymentButton.addEventListener('click', pay);
    blikCodeInput.addEventListener('input', onBlikCodeKeyUp);
    paymentsInputs.forEach(function (input) {
        input.addEventListener('click', onPaymentInputClick)
    });
})
