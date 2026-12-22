import {JSEncrypt} from "jsencrypt";
import $ from "jquery";
import { getCreditCardNameByNumber, isSecurityCodeValid, isExpirationDateValid, isValid as isCardNumberValid } from 'creditcard.js'

$(document).on('click', '.agreement_text_scroller', function (event) {
    event.preventDefault();
    var fullText = $(this).closest('div').find('p:nth-of-type(2)');

    if (fullText.is(":visible")) {
        $(this).text($(this).attr('data-more'));
        fullText.hide();
    } else {
        $(this).text($(this).attr('data-less'));
        fullText.show();
    }
});

$(document).ready(function () {
    // only the channel field of the selected payment method is submitted
    function syncChannelFields() {
        const paymentMethod = $('input[name="payment_method"]:checked').val();

        if (!paymentMethod) {
            return;
        }

        $('.payment_box [name="tpay-channel-id"]').prop('disabled', true);
        $('.payment_box.payment_method_' + paymentMethod + ' [name="tpay-channel-id"]').prop('disabled', false);

        if (paymentMethod !== 'tpaysf') {
            $('#place_order').removeClass('stop_propagation');
        }
    }

    syncChannelFields();
    $(document.body).on('updated_checkout', function () {
        syncChannelFields();
    });

    $(document.body).on('change', 'input[name="payment_method"]', function () {
        syncChannelFields();
        $('body').trigger('update_checkout');
    });

    $('form').on('submit', function (e) {
        var paymentMethod = $(this).find('input[name="payment_method"]:checked').val();
        var validateResult = true;

        switch (paymentMethod) {
            case 'tpaypbl':
            case 'pekaoinstallments': {
                const paymentBox = $(this).find('.payment_box.payment_method_' + paymentMethod);
                validateResult = validateTpayPbl(paymentBox.length ? paymentBox : $(this));
                break;
            }
            case 'tpayblik': {
                const aliasInput = document.querySelector('input[name="blik-type"][value="alias"]') as HTMLInputElement;

                if (aliasInput && aliasInput.checked) {
                    validateResult = true;
                    break;
                }

                validateResult = validateTpayBlik();
                break;
            }
            case 'tpaysf': {
                if (!$('input[name="saved-card"]:checked').length && !$('#carddata').val()) {
                    toggleAnotherCardForm(true);
                    $('#card_number').addClass('wrong');
                    validateResult = false;
                }
                break;
            }
            default: {
                validateResult = true;
                break;
            }
        }

        if (!validateResult) {
            e.preventDefault();
            e.stopImmediatePropagation();
        }
    });

    function validateTpayPbl($container) {
        const channelFields = $container.find('input[name="tpay-channel-id"], select[name="tpay-channel-id"]');
        const selectedChannel = $container.find('input[name="tpay-channel-id"]:checked, select[name="tpay-channel-id"]');

        if (!selectedChannel.length && channelFields.length !== 0) {
            const pblContainer = $container.find('.tpay-pbl-container');
            if (pblContainer.length && pblContainer.offset()) {
                $('html, body').animate({
                    scrollTop: pblContainer.offset().top - 180
                }, 300);
            }
            $container.find('.pbl-error').slideDown(250);

            return false;
        } else {
            $container.find('.pbl-error').slideUp(250);

            return true;
        }
    }

    function validateTpayBlik() {
        const blikInput = $('input[name=blik0]');

        if (blikInput.length) {
            blikInput[0].value = getCleanBlikCode(blikInput[0].value);
            let x = blikInput[0].value;
            let match = /^[0-9]{6}$/.exec(x);

            if (match === null) {
                const blikForm = $('.tpay_blik-payment-form');
                if (blikForm.length && blikForm.offset()) {
                    $('html, body').animate({
                        scrollTop: blikForm.offset().top - 180
                    }, 300);
                }
                $('.blik0-error').slideDown(250);
            }

            return match !== null;
        }

        return true;
    }

    function getCleanBlikCode(blikCode) {
        return (blikCode || '').replace(/[^0-9]/g, '').substring(0, 6);
    }

    $('body').on('click', 'li.wc_payment_method > label:not([for="payment_method_tpaysf"])', function () {
        $("#carddata").val('');
        $("#card_vendor").val(getCreditCardNameByNumber(''));
        $("#card_short_code").val('');
        $('#card_number').val('');
        $('#expiry_date').val('');
        $('#cvc').val('');
        $('#place_order').removeClass('stop_propagation');
        $('.card-container .wrong').removeClass('wrong');
    });

    function toggleAnotherCardForm(show) {
        if (show) {
            $('#another-card-form').show();
        } else {
            $('#another-card-form').hide();
            clear_card_fields();
        }
    }

    // Click handler
    $('body').on('click', '.saved-card-label input, .another-card-label input', function () {

        const isAnother = $(this).closest('.another-card-label').length > 0;

        $('.saved-card-label input, .another-card-label input')
            .not(this)
            .prop('checked', false);

        $('.saved-cards input').not($(this)).attr('name', 'saved-card-unchecked');
        $(this).attr('name', isAnother ? 'another-card' : 'saved-card');

        toggleAnotherCardForm(isAnother);
    });

    // Initial state
    const hasSavedCards = $('.saved-card-label').length > 0;
    if (!hasSavedCards) {
        toggleAnotherCardForm(true);
    }

    function clear_card_fields() {
        $("#carddata").val('');
        $("#card_vendor").val(getCreditCardNameByNumber(''));
        $("#card_short_code").val('');
        $('#card_number').val('');
        $('#expiry_date').val('');
        $('#cvc').val('');
        $('#place_order').removeClass('stop_propagation');
        $('.card-container .wrong').removeClass('wrong');
    }

    $('body').on('click', '[class*="tpay_blik-payment-"]', function () {
        $('[class*="tpay_blik-payment-"]').removeClass('active');
        $(this).addClass('active');
        $(this).find('[name="blik-type"]').prop('checked', 'checked');

        var blik0CodeInput = document.getElementById('blik0-code') as HTMLInputElement;
        if (!blik0CodeInput || blik0CodeInput.dataset.tpayBlikBound) {
            return;
        }
        blik0CodeInput.dataset.tpayBlikBound = '1';
        blik0CodeInput.addEventListener('input', onBlikCodeKeyUp);

        function onBlikCodeKeyUp() {
            const valueAsArray = getFormCleanBlikCode().split('');
            if (valueAsArray.length > 3) {
                valueAsArray.splice(3, 0, ' ');
            }
            blik0CodeInput.value = valueAsArray.join('');
        }

        function getFormCleanBlikCode() {
            return (blik0CodeInput.value || '').replace(/[^0-9]/g, '').substring(0, 6);
        }
    });
    $('body').on('keyup input', '.tpay-sf #card_number', function () {
        $('#carddata').val('');
        $('.saved-cards').find('input[type="radio"]').prop('checked', false).attr('name', 'saved-card-unchecked');
        new CardPayment($('.tpay-sf').attr('data-pubkey'));
    });
    $('body').on('click', '#place_order', function (e) {
        if ($('input[name="payment_method"]:checked').val() === 'tpaysf'
            && !$('input[name="saved-card"]:checked').length
            && !$('#carddata').val()
            && ($('.tpay-sf').attr('data-pubkey') || '') !== ''
            && $('.tpay-sf').length > 0
        ) {
            e.preventDefault();
            e.stopImmediatePropagation();
            toggleAnotherCardForm(true);

            const pubkey = $('.tpay-sf').attr('data-pubkey');
            new CardPayment(pubkey);

            const numberInput = $('#card_number'),
                expiryInput = $('#expiry_date'),
                cvcInput = $('#cvc');
            numberInput.trigger('blur');
            expiryInput.trigger('blur');
            cvcInput.trigger('blur');

            if ($('.card-container .wrong').length !== 0) {
                return;
            }

            if (tokenize_card(pubkey)) {
                $('#place_order').removeClass('stop_propagation');
                setTimeout(function () {
                    $('#place_order').closest('form').submit();
                }, 100);
            }
        }
    });
});

function tokenize_card(pubkey) {
    var numberInput = $('#card_number'),
        expiryInput = $('#expiry_date'),
        cvcInput = $('#cvc');
    var cardNumber = (numberInput.val() || '').replace(/\s/g, ''),
        expiry = (expiryInput.val() || '').replace(/\s/g, ''),
        cvc = (cvcInput.val() || '').replace(/\s/g, ''),
        expiryParts = expiry.split('/'),
        encrypt = new JSEncrypt(),
        encrypted;

    if (!cardNumber
        || !isCardNumberValid(cardNumber)
        || expiryParts.length !== 2
        || !isExpirationDateValid(expiryParts[0], expiryParts[1])
        || !isSecurityCodeValid(cardNumber, cvc)
    ) {
        numberInput.addClass('wrong');

        return false;
    }

    var cd = cardNumber + '|' + expiry + '|' + cvc + '|' + document.location.origin;

    try {
        // a PEM key is used as is, the Base64 key of the Merchant Panel is decoded first
        encrypt.setPublicKey(/-----BEGIN (?:RSA )?PUBLIC KEY-----/.test(pubkey) ? pubkey : atob(pubkey));
        encrypted = encrypt.encrypt(cd);
    } catch (error) {
        encrypted = false;
    }

    if (typeof encrypted !== 'string' || encrypted.length === 0) {
        $('#carddata').val('');
        numberInput.addClass('wrong');

        return false;
    }

    $("#carddata").val(encrypted);
    $("#card_vendor").val(getCreditCardNameByNumber(cardNumber));
    $("#card_short_code").val(cardNumber.substr(-4));
    numberInput.val('');
    expiryInput.val('');
    cvcInput.val('');

    return true;
}

function CardPayment(pubkey) {
    this.pubkey = pubkey;
    var numberInput = $('#card_number'),
        expiryInput = $('#expiry_date'),
        cvcInput = $('#cvc'),
        nameInput = $('#c_name'),
        emailInput = $('#c_email'),
        termsOfServiceInput = $('#tpay-cards-accept-regulations-checkbox');
    const TRIGGER_EVENTS = 'input change blur';

    function SubmitPayment() {
        var cardNumber = numberInput.val().replace(/\s/g, ''),
            cd = cardNumber + '|' + expiryInput.val().replace(/\s/g, '') + '|' + cvcInput.val().replace(/\s/g, '') + '|' + document.location.origin,
            encrypt = new JSEncrypt(),
            decoded = atob(pubkey),
            encrypted;
        $("#card_continue_btn").fadeOut();
        $("#loading_scr").fadeIn();
        encrypt.setPublicKey(decoded);
        encrypted = encrypt.encrypt(cd);
        $("#carddata").val(encrypted);
        $("#card_vendor").val(getCreditCardNameByNumber(cardNumber));
        $("#card_short_code").val(cardNumber.substr(-4));
        numberInput.val('');
        expiryInput.val('');
        cvcInput.val('');
    }

    function setWrong($elem) {
        $elem.addClass('wrong').removeClass('valid');
    }

    function setValid($elem) {
        $elem.addClass('valid').removeClass('wrong');
    }

    function validateCcNumber($elem) {
        var isValid = false,
            ccNumber = $elem.val().replace(/\s/g, ''),
            supported = ['Mastercard', 'Maestro', 'Visa'],
            type = getCreditCardNameByNumber(ccNumber),
            notValidNote = $('#info_msg_not_valid'),
            cardTypeHolder = $('.tpay-card-icon'),
            notSupportedNote = $('#info_msg_not_supported');
        cardTypeHolder.attr('class', 'tpay-card-icon');

        if (supported.indexOf(type) < 0 && type !== null && ccNumber.length > 1) {
            showElem(notSupportedNote);
            hideElem(notValidNote);
            setWrong($elem);
        } else if (supported.indexOf(type) > -1 && isCardNumberValid(ccNumber)) {
            setValid($elem);
            hideElem(notSupportedNote);
            hideElem(notValidNote);
            isValid = true;
        } else if (ccNumber.length < 4) {
            hideElem(notSupportedNote);
            hideElem(notValidNote);
            setWrong($elem);
        } else {
            setWrong($elem);
            showElem(notValidNote);
            hideElem(notSupportedNote);
        }
        if (type !== '') {
            cardTypeHolder.addClass('tpay-' + type + '-icon');
        }
        if (cvcInput.val()) {
            if (isSecurityCodeValid(ccNumber, cvcInput.val().replace(/\s/g, ''))) {
                setValid(cvcInput);
            } else {
                setWrong(cvcInput);
            }
        }

        return isValid;
    }

    function hideElem($elem) {
        $elem.css('display', 'none');
    }

    function showElem($elem) {
        $elem.css('display', 'block');
    }

    function validateExpiryDate($elem) {
        let isValid = false;
        let [month, year] = $elem.val().split('/')

        if (!isExpirationDateValid(month, year)) {
            setWrong($elem);
        } else {
            setValid($elem);
            isValid = true;
        }

        return isValid;
    }

    function validateCvc($elem) {
        var isValid = false;
        if (isSecurityCodeValid(numberInput.val().replace(/\s/g, ''), $elem.val().replace(/\s/g, ''))) {
            setValid($elem);
            isValid = true;
        } else {
            setWrong($elem);
        }

        return isValid;
    }

    function validateName($elem) {
        var isValid = false;
        if ($elem.val().length < 3) {
            setWrong($elem);
        } else {
            isValid = true;
            setValid($elem);
        }

        return isValid;
    }

    function validateEmail($elem) {
        var isValid = false;
        if (!$elem.formance('validate_email')) {
            setWrong($elem);
        } else {
            isValid = true;
            setValid($elem);
        }

        return isValid;
    }

    function checkName() {
        if (nameInput.length > 0) {
            return validateName(nameInput);
        }

        return true;
    }

    function checkEmail() {
        if (emailInput.length > 0) {
            return validateEmail(emailInput);
        }

        return true;
    }

    function validateTos($elem) {
        if ($elem.is(':checked')) {
            setValid($elem);

            return true;
        } else {
            setWrong($elem);

            return false;
        }
    }

    function checkForm() {
        var isValidForm = false;
        if (
            validateCcNumber(numberInput)
            && validateExpiryDate(expiryInput)
            && validateCvc(cvcInput)
            && checkName()
            && checkEmail()
            && validateTos(termsOfServiceInput)
        ) {
            isValidForm = true;
        }

        return isValidForm;
    }

    $('#place_order').addClass('stop_propagation');
    // the listeners are bound once, CardPayment() runs on every key press in the card number
    if (numberInput.data('tpayUtInit')) {
        return;
    }
    numberInput.data('tpayUtInit', true);
    numberInput.on(TRIGGER_EVENTS, function () {
        validateCcNumber($(this));
    });
    expiryInput.on(TRIGGER_EVENTS, function () {
        validateExpiryDate($(this));
    });
    cvcInput.on(TRIGGER_EVENTS, function () {
        validateCvc($(this));
    });
    nameInput.on(TRIGGER_EVENTS, function () {
        validateName($(this));
    });
    emailInput.on(TRIGGER_EVENTS, function () {
        validateEmail($(this));
    });
    termsOfServiceInput.on(TRIGGER_EVENTS, function () {
        validateTos($(this));
    });

}

$('document').ready(function () {
    $('input[name=savedId]').first().prop('checked', "checked");
    handleForm();
});

function handleForm() {
    $('input[name=savedId]').each(function () {
        $(this).click(function () {
            if ($(this).is(":checked")) {
                if ($(this).val() !== 'new') {
                    $('#card_form').css({opacity: 1.0}).animate({opacity: 0.0}, 500);
                    setTimeout(
                        function () {
                            $('#card_form').css({display: "none"})
                        }, 500
                    );
                }
            }

        });
    });
    $('#newCard').click(function () {
        if ($(this).is(":checked")) {
            $('#card_form').css({opacity: 0.0, display: "block"}).animate({opacity: 1.0}, 500);
        }
    });
}


function cc_format(value) {
    var v = value.replace(/\s+/g, '').replace(/[^0-9]/gi, '')
    var matches = v.match(/\d{4,16}/g);
    var match = matches && matches[0] || ''
    var parts = []

    for (i = 0, len = match.length; i < len; i += 4) {
        parts.push(match.substring(i, i + 4))
    }

    if (parts.length) {
        return parts.join(' ')
    } else {
        return value
    }
}


function chunk(str, n) {
    var ret = [];
    var i;
    var len;

    for (i = 0, len = str.length; i < len; i += n) {
        ret.push(str.substr(i, n))
    }

    return ret
}



