import {zipSync,strToU8} from 'fflate';

const xml = text => String(text).replace(/[\x00-\x08\x0b\x0c\x0e-\x1f]/g,'').replaceAll('&','&amp;').replaceAll('<','&lt;').replaceAll('>','&gt;');
const file = body => strToU8('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'+body);
const relationship = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
const references = new WeakMap();
function inline(node,marks='') {
    if (references.has(node)) {
        const ref = references.get(node);
        if (node.tagName === 'IMG') return ref;
        return '<w:hyperlink r:id="'+ref+'">'+[...node.childNodes].map(child=>inline(child,marks)).join('')+'</w:hyperlink>';
    }
    if (node.nodeType === 3 || node.tagName === 'IMG') {
        const value = node.nodeType === 3 ? node.data : '['+(node.alt || node.getAttribute('src'))+']';
        return '<w:r><w:rPr>'+marks+'</w:rPr><w:t xml:space="preserve">'+xml(value).replaceAll('\n','</w:t><w:br/><w:t xml:space="preserve">')+'</w:t></w:r>';
    }
    if (node.tagName === 'BR') return '<w:r><w:br/></w:r>';
    const style = {STRONG:'b',B:'b',I:'i',EM:'i',U:'u w:val="single"',S:'strike',STRIKE:'strike',SUB:'vertAlign w:val="subscript"',SUP:'vertAlign w:val="superscript"'}[node.tagName];
    if (style) marks += '<w:'+style+'/>';
    if (node.style?.fontSize.endsWith('px')) marks += '<w:sz w:val="'+Math.round(parseFloat(node.style.fontSize)*1.5)+'"/>';
    return [...node.childNodes].map(child=>inline(child,marks)).join('');
}
function blocks(parent) {
    return [...parent.childNodes].map(node=>{
        const tag = node.tagName;
        if (node.dataset?.le === 'page-break') return '<w:p><w:r><w:br w:type="page"/></w:r></w:p>';
        if (['DIV','BLOCKQUOTE','FIGURE','UL','OL'].includes(tag)) return blocks(node);
        if (tag === 'TABLE') {
            const rows = [...node.rows].map(row=>'<w:tr>'+[...row.cells].map(cell=>
                '<w:tc><w:tcPr><w:gridSpan w:val="'+cell.colSpan+'"/></w:tcPr><w:p>'+inline(cell,cell.tagName==='TH'?'<w:b/>':'')+'</w:p></w:tc>').join('')+'</w:tr>');
            return '<w:tbl><w:tblPr><w:tblBorders>'+['top','bottom','left','right','insideH','insideV'].map(side=>'<w:'+side+' w:val="single" w:sz="4" w:color="BCCCDC"/>').join('')+'</w:tblBorders></w:tblPr><w:tblGrid/>'+rows.join('')+'</w:tbl>';
        }
        const heading = /^H[1-6]$/.test(tag);
        const align = node.style?.textAlign;
        const prefix = tag==='LI' ? (parent.tagName==='OL' ? [...parent.children].indexOf(node)+1+'. ' : '• ') : '';
        return '<w:p><w:pPr>'+(heading ? '<w:pStyle w:val="Heading'+tag[1]+'"/>' : '')+
            (align ? '<w:jc w:val="'+(align==='justify'?'both':align)+'"/>' : '')+'</w:pPr>'+
            (prefix ? '<w:r><w:t xml:space="preserve">'+prefix+'</w:t></w:r>' : '')+
            inline(node,heading ? '<w:b/><w:sz w:val="'+(44-4*tag[1])+'"/>' : '')+'</w:p>';
    }).join('');
}
async function picture(node,id,media) {
    const source = new Image();
    source.src = node.src;
    await source.decode();
    const canvas = document.createElement('canvas');
    const scale = Math.min(1,1600/Math.max(source.naturalWidth,source.naturalHeight));
    canvas.width = Math.max(1,Math.round(source.naturalWidth*scale));
    canvas.height = Math.max(1,Math.round(source.naturalHeight*scale));
    canvas.getContext('2d').drawImage(source,0,0,canvas.width,canvas.height);
    const blob = await new Promise(resolve=>canvas.toBlob(resolve,'image/png'));
    const width = Math.round(Math.min(canvas.width,575*(parseFloat(node.style.width)||100)/100)*9525);
    const extent = 'cx="'+width+'" cy="'+Math.round(width*canvas.height/canvas.width)+'"';
    media['word/media/'+id+'.png'] = new Uint8Array(await blob.arrayBuffer());
    return '<w:r><w:drawing><wp:inline><wp:extent '+extent+'/><wp:docPr id="'+id+'" name="Image '+id+'" descr="'+xml(node.alt).replaceAll('"','&quot;')+'"/>'+
        '<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic>'+
        '<pic:nvPicPr><pic:cNvPr id="'+id+'" name="'+id+'.png"/><pic:cNvPicPr/></pic:nvPicPr>'+
        '<pic:blipFill><a:blip r:embed="rId'+id+'"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'+
        '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext '+extent+'/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'+
        '</pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';
}

export async function wordFile(html) {
    const root = new DOMParser().parseFromString(html,'text/html').body;
    const media = {}, links = [];
    for (const node of root.querySelectorAll('img[src],a[href]')) {
        const id = links.length+1;
        if (node.tagName === 'IMG') {
            try {
                references.set(node,await picture(node,id,media));
                links.push('<Relationship Id="rId'+id+'" Type="'+relationship+'/image" Target="media/'+id+'.png"/>');
            } catch { /* Missing pictures retain their alternative text. */ }
        } else {
            references.set(node,'rId'+id);
            links.push('<Relationship Id="rId'+id+'" Type="'+relationship+'/hyperlink" TargetMode="External" Target="'+xml(node.href).replaceAll('"','&quot;')+'"/>');
        }
    }
    const page = root.querySelector('[data-le^="page-"]:not([data-le="page-break"])')?.dataset.le || '';
    const [width,height] = page.includes('letter') ? [12240,15840] : [11906,16838];
    const landscape = page.includes('landscape'), margin = page.includes('narrow') ? 720 : 1440;
    const section = '<w:sectPr><w:pgSz w:w="'+(landscape?height:width)+'" w:h="'+(landscape?width:height)+'" w:orient="'+(landscape?'landscape':'portrait')+'"/>'+
        '<w:pgMar w:top="'+margin+'" w:bottom="'+margin+'" w:left="'+margin+'" w:right="'+margin+'" w:header="720" w:footer="720" w:gutter="0"/></w:sectPr>';
    return zipSync({
        ...media,
        'word/_rels/document.xml.rels':file('<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'+links.join('')+'</Relationships>'),
        '[Content_Types].xml':file('<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="png" ContentType="image/png"/><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>'),
        '_rels/.rels':file('<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>'),
        'word/document.xml':file('<w:document xmlns:r="'+relationship+'" xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'+blocks(root)+section+'</w:body></w:document>')
    });
}
