import {JSEncrypt} from "jsencrypt";
import {getSetting} from '@woocommerce/settings';
import {registerPaymentMethod} from '@woocommerce/blocks-registry';
import {useEffect} from '@wordpress/element';
import {getCreditCardNameByNumber, isExpirationDateValid, isSecurityCodeValid, isValid as isCardNumberValid} from 'creditcard.js'
import c2pIcon from "../../../views/img/c2p-icon.svg"

let settings = getSetting('tpaysf_data');

type CardData = {
    'saved-card'?: string
    carddata?: string
}

function tokenize_card(pubkey: string): string {
    var numberInput: HTMLInputElement = document.querySelector('#card_number'),
        expiryInput: HTMLInputElement = document.querySelector('#expiry_date'),
        cvcInput: HTMLInputElement = document.querySelector('#cvc');
    var cardNumber = numberInput ? numberInput.value.replace(/\s/g, '') : '',
        expiry = expiryInput ? expiryInput.value.replace(/\s/g, '') : '',
        cvc = cvcInput ? cvcInput.value.replace(/\s/g, '') : '',
        expiryParts = expiry.split('/'),
        encrypt = new JSEncrypt(),
        encrypted;

    if (!pubkey
        || !cardNumber
        || !isCardNumberValid(cardNumber)
        || expiryParts.length !== 2
        || !isExpirationDateValid(expiryParts[0], expiryParts[1])
        || !isSecurityCodeValid(cardNumber, cvc)
    ) {
        return '';
    }

    try {
        // a PEM key is used as is, the Base64 key of the Merchant Panel is decoded first
        encrypt.setPublicKey(/-----BEGIN (?:RSA )?PUBLIC KEY-----/.test(pubkey) ? pubkey : atob(pubkey));
        encrypted = encrypt.encrypt(cardNumber + '|' + expiry + '|' + cvc + '|' + document.location.origin);
    } catch (error) {
        encrypted = '';
    }

    if (typeof encrypted !== 'string' || encrypted.length === 0) {
        return '';
    }

    document.querySelector('#carddata').value = encrypted;
    document.querySelector('#card_vendor').value = getCreditCardNameByNumber(cardNumber);
    document.querySelector('#card_short_code').value = cardNumber.substr(-4);
    numberInput.value = '';
    expiryInput.value = '';
    cvcInput.value = '';

    return encrypted;
}

const Content = (props) => {
    const {eventRegistration, emitResponse} = props;
    const {onPaymentSetup} = eventRegistration;
    useEffect(() => {
        const unsubscribe = onPaymentSetup(async () => {
            const data: CardData = {};
            const savedCard: HTMLInputElement = document.querySelector('input[name="saved-card"]:checked');

            if (savedCard && savedCard.value !== 'another-card') {
                data['saved-card'] = String(savedCard.value);
            } else {
                const saveCard: HTMLInputElement = document.querySelector('input[name="save-card"]:checked')
                const sfForm = document.querySelector('.tpay-sf');
                const encrypted = tokenize_card(sfForm ? sfForm.getAttribute('data-pubkey') : '');

                if (encrypted) {
                    data.carddata = encrypted;
                    data.card_vendor = document.querySelector('#card_vendor').value;
                    data.card_short_code = document.querySelector('#card_short_code').value;

                    if (saveCard) {
                        data['save-card'] = saveCard.value;
                    }
                }
            }

            if (data.carddata || data['saved-card']) {
                return {
                    type: emitResponse.responseTypes.SUCCESS,
                    meta: {
                        paymentMethodData: data,
                    },
                };
            }

            return {
                type: emitResponse.responseTypes.ERROR,
                message: 'Payment method ID does not exists',
            };
        });
        return () => {
            unsubscribe();
        };
    }, [
        emitResponse.responseTypes.ERROR,
        emitResponse.responseTypes.SUCCESS,
        onPaymentSetup,
    ]);

    return (
        <>
            <div dangerouslySetInnerHTML={{__html: settings.fields}}></div>
        </>
    )
};

let Label = () => {
    return (
        <>
            <span className="payment-label">
                <div>{settings.title}</div>
                <div className="combined-icons">
                    <img src={c2pIcon} />
                    <div className="icon-separator"></div>
                    <img alt={settings.title} src={settings.icon}/>
                </div>
            </span>
        </>
    )
};

let Block_Gateway = {
    name: 'tpaysf',
    label: <Label/>,
    content: <Content/>,
    edit: null,
    canMakePayment: () => true,
    ariaLabel: settings.title ?? '',
    supports: {
        features: settings.supports,
    },
};

registerPaymentMethod(Block_Gateway);


