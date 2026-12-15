const providers = new WeakMap();
export function setProvider(input, provider) {
    if (provider) providers.set(input,provider);
    else providers.delete(input);
}
export const library = input => providers.get(input) || input.dataset.imageLibrary;
export async function images(input, data, signal) {
    const endpoint = library(input);
    if (typeof endpoint === 'function') return endpoint({input,data,signal});
    if (data) data.set('_token',input.form?.elements.namedItem('_token')?.value || input.dataset.csrf || '');
    const response = await fetch(endpoint,{
        method:data ? 'POST' : 'GET',body:data,signal,
        headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'}
    });
    const result = await response.json().catch(()=>({}));
    if (!response.ok) throw Error(result.message || 'Image request failed. Check access and file size.');
    return result;
}
