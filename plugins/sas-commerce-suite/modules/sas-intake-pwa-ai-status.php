<?php
/**
 * Plugin Name: SAS Intake PWA AI Status
 * Description: Adds AI processing status/result display to the SAS mobile intake app after submission.
 * Version: 0.1.0
 */
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'wp_footer', function () {
    if ( ! is_page( 'intake' ) || ! is_user_logged_in() || ! current_user_can( 'manage_woocommerce' ) ) return;
    $key = (string) get_option( 'sas_intake_api_key', '' );
    if ( $key === '' ) return;
    ?>
    <script>
    (function(){
        const cfg=window.SAS_INTAKE_CONFIG;if(!cfg)return;
        const oldFetch=window.fetch;
        window.fetch=async function(input,init){
            const response=await oldFetch(input,init);
            try{
                const url=typeof input==='string'?input:(input&&input.url)||'';
                if(url===cfg.itemsUrl && init && String(init.method||'GET').toUpperCase()==='POST'){
                    const clone=response.clone(); const data=await clone.json();
                    if(response.ok && data && data.item_id){
                        localStorage.setItem('sasLastIntakeItemId',String(data.item_id));
                        setTimeout(()=>pollAI(data.item_id),1500);
                    }
                }
            }catch(e){}
            return response;
        };

        function money(v){return (typeof v==='number'||(/^\d+(\.\d+)?$/.test(String(v||''))))?'£'+Number(v).toFixed(2):'—'}
        function ensureBox(){
            let box=document.getElementById('sas-ai-result-box');
            if(box)return box;
            const shell=document.querySelector('.sas-intake-shell'); if(!shell)return null;
            box=document.createElement('section');box.id='sas-ai-result-box';box.className='sas-card';box.style.display='none';
            box.innerHTML='<h2>AI identification</h2><div id="sas-ai-result-content" class="sas-help">Waiting for AI…</div>';
            const recent=[...shell.querySelectorAll('.sas-card')].pop();shell.insertBefore(box,recent||null);return box;
        }
        async function pollAI(itemId){
            const box=ensureBox();if(!box)return;box.style.display='block';const content=document.getElementById('sas-ai-result-content');
            let attempts=0; const max=40;
            async function tick(){
                attempts++;
                try{
                    const r=await oldFetch(cfg.itemsUrl+'/'+itemId+'/ai-result',{headers:{'X-SAS-Intake-Key':cfg.apiKey},credentials:'same-origin'});
                    const d=await r.json();
                    if(!r.ok)throw new Error(d.message||'Could not read AI result');
                    if(d.status==='ai_error'){content.innerHTML='<div style="color:#7a271a"><strong>AI processing error:</strong> '+escapeHtml(d.error||'Unknown error')+'</div>';return;}
                    if(d.status==='ai_ready' && d.result){render(d.result);return;}
                    content.textContent='AI is '+String(d.status||'processing').replaceAll('_',' ')+'…';
                    if(attempts<max)setTimeout(tick,3000);
                    else content.textContent='AI processing is taking longer than expected. You can review it later in the Intake Queue.';
                }catch(e){if(attempts<max)setTimeout(tick,3500);else content.textContent='Could not load AI status.';}
            }
            tick();
        }
        function escapeHtml(s){return String(s??'').replace(/[&<>"]/g,m=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[m]));}
        function render(r){
            const i=r.identification||{}, p=r.pricing||{}, rev=r.review||{}, comps=Array.isArray(r.comparables)?r.comparables:[];
            let h='<div style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:8px">';
            [['Type',i.product_type],['Brand',i.brand],['Model',i.model],['Reference',i.mpn_reference],['Year',i.year_build_date],['Confidence',i.confidence!==undefined?i.confidence+'%':'—']].forEach(x=>{h+='<div style="padding:10px;border:1px solid #dbe2ee;border-radius:8px"><strong>'+escapeHtml(x[0])+'</strong><br>'+escapeHtml(x[1]||'—')+'</div>'});h+='</div>';
            h+='<h3 style="margin:16px 0 8px;color:#071747">Suggested pricing</h3><div style="line-height:1.7"><strong>Low:</strong> '+money(p.low)+' &nbsp; <strong>Typical:</strong> '+money(p.typical)+' &nbsp; <strong>High:</strong> '+money(p.high)+'<br><strong>SAS:</strong> '+money(p.recommended_sas)+' &nbsp; <strong>eBay:</strong> '+money(p.recommended_ebay)+'</div>';
            if(comps.length){h+='<h3 style="margin:16px 0 8px;color:#071747">Comparables</h3><ul style="padding-left:20px">';comps.slice(0,5).forEach(c=>{h+='<li>'+escapeHtml(c.title||'Comparable')+(c.price!==null&&c.price!==undefined?' — '+money(c.price):'')+(c.status?' ('+escapeHtml(c.status)+')':'')+'</li>'});h+='</ul>';}
            if(Array.isArray(rev.warnings)&&rev.warnings.length)h+='<div style="margin-top:10px;padding:10px;border-left:4px solid #b42318;background:#fff1f0;color:#7a271a"><strong>Warnings:</strong> '+escapeHtml(rev.warnings.join(' · '))+'</div>';
            if(Array.isArray(rev.questions)&&rev.questions.length)h+='<div style="margin-top:10px;padding:10px;border-left:4px solid #b58a2a;background:#fff8e7;color:#6f4e00"><strong>Check:</strong> '+escapeHtml(rev.questions.join(' · '))+'</div>';
            document.getElementById('sas-ai-result-content').innerHTML=h;
        }
        const last=localStorage.getItem('sasLastIntakeItemId');if(last)setTimeout(()=>pollAI(last),1000);
    })();
    </script>
    <?php
}, 99 );
