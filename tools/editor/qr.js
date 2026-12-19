import qr from 'qrcode-generator';

qr.stringToBytes = value => Array.from(new TextEncoder().encode(value));
export function encode(text) {
    const code = qr(0, 'M');
    code.addData(text);
    code.make();
    return code.createDataURL(4);
}
