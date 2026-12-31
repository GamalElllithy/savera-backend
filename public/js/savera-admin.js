// SAVERA admin: drawer, image preview, live discount preview, dirty save bar.
document.getElementById('drawerBtn')?.addEventListener('click',e=>{
 const d=document.getElementById('drawer');const open=d.classList.toggle('open');
 e.currentTarget.setAttribute('aria-expanded',open);});
const img=document.getElementById('imageInput'),prev=document.getElementById('imagePreview');
img?.addEventListener('change',()=>{if(img.files[0])prev.src=URL.createObjectURL(img.files[0]);});
const price=document.getElementById('price'),compare=document.getElementById('compare'),out=document.getElementById('discountPreview');
function upd(){if(!price||!compare||!out)return;const p=parseFloat(price.value),c=parseFloat(compare.value);
 out.textContent=(p>0&&c>p)?('−'+Math.round((1-p/c)*100)+'%'):'';}
price?.addEventListener('input',upd);compare?.addEventListener('input',upd);upd();
