(function(){
  'use strict';
  var L=window.SCHRI18n||{};
  function tr(i){return Object.prototype.hasOwnProperty.call(L,'s'+i)?L['s'+i]:'';}
  function format(template,values){return template.replace(/%(\d+)\$[ds]/g,function(match,index){return String(values[Number(index)-1]);});}
  function items(count){
    var index=count===1?0:2;
    if(L.language==='hr'){
      var last=count%10,lastTwo=count%100;
      index=last===1 && lastTwo!==11?0:(last>=2 && last<=4 && (lastTwo<12 || lastTwo>14)?1:2);
    }
    return format((L.itemForms||[])[index]||'%1$d',[count]);
  }


  function announce(message){
    var region=document.getElementById('schr-a11y-status');
    if(!region || !message) return;
    region.textContent='';
    window.setTimeout(function(){region.textContent=message;},20);
  }

  function updateProgressA11y(box,pct,text){
    if(!box) return;
    box.setAttribute('aria-valuenow',String(pct));
    box.setAttribute('aria-valuetext',text || (pct+'%'));
  }

  document.addEventListener('click', function(e){
    var btn=e.target.closest('.schr-copy');
    if(!btn) return;
    var text=btn.getAttribute('data-copy')||'';
    if(!text) return;
    navigator.clipboard.writeText(text).then(function(){
      var old=btn.textContent; btn.textContent=tr(0); btn.setAttribute('aria-label',tr(1)); announce(tr(2));
      setTimeout(function(){btn.textContent=old;btn.removeAttribute('aria-label');},1400);
    });
  });

  document.addEventListener('submit', function(e){
    var form=e.target;
    var msg=form.getAttribute && form.getAttribute('data-schr-confirm');
    if(msg && !window.confirm(msg)) e.preventDefault();
  });

  function toggleGroup(select){
    if(!select) return;
    var root=select.closest('.woocommerce_variation') || select.closest('.options_group') || document;
    var show=select.value==='product';
    root.querySelectorAll('.schr-product-only').forEach(function(el){el.style.display=show?'':'none';});
  }
  function toggleFirstListing(checkbox){
    var root=checkbox.closest('.woocommerce_variation') || checkbox.closest('.options_group');
    if(!root) return;
    root.querySelectorAll('.schr-first-listing-date').forEach(function(row){
      var input=row.querySelector('input');
      row.hidden=!checkbox.checked;
      row.style.display=checkbox.checked?'':'none';
      if(input){input.disabled=!checkbox.checked;input.required=checkbox.checked;}
    });
  }
  function initProductFields(){
    document.querySelectorAll('select[name="_schr_item_kind"], select[name^="_schr_item_kind["]').forEach(toggleGroup);
    document.querySelectorAll('input[name="_schr_introduced_later"], input[name^="_schr_introduced_later["]').forEach(toggleFirstListing);
  }
  document.addEventListener('change', function(e){
    if(e.target.matches('select[name="_schr_item_kind"], select[name^="_schr_item_kind["]')) toggleGroup(e.target);
    if(e.target.matches('input[name="_schr_introduced_later"], input[name^="_schr_introduced_later["]')) toggleFirstListing(e.target);
  });
  document.addEventListener('DOMContentLoaded', initProductFields);
  if(window.jQuery){ window.jQuery(document.body).on('woocommerce_variations_loaded woocommerce_variations_added', initProductFields); }

  function bulkApi(action, payload){
    var data=new URLSearchParams();
    data.append('action', action);
    data.append('nonce', window.SCHRBulk.nonce);
    Object.keys(payload||{}).forEach(function(k){data.append(k,payload[k]);});
    return fetch(window.SCHRBulk.ajaxUrl, {
      method:'POST',
      credentials:'same-origin',
      headers:{'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'},
      body:data.toString()
    }).then(function(r){return r.json();}).then(function(json){
      if(!json || !json.success) throw new Error((json && json.data && json.data.message) || tr(11));
      return json.data;
    });
  }

  function countKey(operation){
    if(operation==='populate_anchor') return 'missing_anchor';
    if(operation==='sale_name') return 'missing_sale_name';
    if(operation==='mark_introduced') return 'introduced_candidates';
    return '';
  }

  function renderBulkStatus(status){
    document.querySelectorAll('[data-count]').forEach(function(el){
      var key=el.getAttribute('data-count');
      if(Object.prototype.hasOwnProperty.call(status,key)) el.textContent=status[key];
    });
    document.querySelectorAll('[data-preview]').forEach(function(list){
      var op=list.getAttribute('data-preview');
      var names=(status.previews && status.previews[op]) || [];
      list.innerHTML='';
      if(!names.length){
        var li=document.createElement('li'); li.textContent=tr(21); list.appendChild(li);
      } else {
        names.forEach(function(name){var li=document.createElement('li');li.textContent=name;list.appendChild(li);});
      }
    });
    document.querySelectorAll('.schr-bulk-run').forEach(function(btn){
      var key=countKey(btn.getAttribute('data-operation'));
      btn.disabled=!key || Number(status[key]||0)===0;
    });
  }

  function setBulkMessage(text, tone){
    var el=document.getElementById('schr-bulk-message');
    if(!el) return;
    el.className='schr-bulk-message'+(tone?' is-'+tone:'');
    el.textContent=text||'';
    if(text) announce(text);
  }

  function setProgress(done,total,text){
    var box=document.getElementById('schr-bulk-progress');
    if(!box) return;
    box.hidden=false;
    var pct=total>0?Math.min(100,Math.round((done/total)*100)):100;
    var bar=box.querySelector('.schr-progress-track span');
    var label=box.querySelector('.schr-progress-text');
    if(bar) bar.style.width=pct+'%';
    var progressText=text || (done+' / '+total+' ('+pct+'%)');
    if(label) label.textContent=progressText;
    updateProgressA11y(box,pct,progressText);
  }

  function loadBulkStatus(){
    if(!window.SCHRBulk || !document.getElementById('schr-bulk-panel')) return Promise.resolve(null);
    setBulkMessage(tr(10),'info');
    return bulkApi('schr_bulk_status',{}).then(function(status){
      renderBulkStatus(status);
      setBulkMessage('');
      return status;
    }).catch(function(err){
      setBulkMessage(err.message,'error');
      return null;
    });
  }

  function runBulk(btn){
    var operation=btn.getAttribute('data-operation');
    var confirmText=btn.getAttribute('data-confirm')||'';
    if(confirmText && !window.confirm(confirmText)) return;

    loadBulkStatus().then(function(initial){
      if(!initial) return;
      var key=countKey(operation);
      var total=Number(initial[key]||0);
      if(total<=0){setBulkMessage(tr(22),'success');return;}
      var saleName=(document.getElementById('schr-bulk-sale-name')||{}).value || 'Akcijska prodaja';
      document.querySelectorAll('.schr-bulk-run,#schr-bulk-refresh').forEach(function(b){b.disabled=true;});
      setProgress(0,total,tr(27));
      setBulkMessage(tr(3),'info');

      function next(){
        bulkApi('schr_bulk_process',{operation:operation,sale_name:saleName}).then(function(status){
          var remaining=Number(status[key]||status.remaining||0);
          var done=Math.max(0,total-remaining);
          setProgress(done,total,done+' / '+total+tr(4));
          if(remaining>0 && Number(status.batch_changed||0)>0){
            window.setTimeout(next,120);
            return;
          }
          if(remaining>0 && Number(status.batch_changed||0)===0){
            setBulkMessage(tr(5),'error');
            document.querySelectorAll('.schr-bulk-run,#schr-bulk-refresh').forEach(function(b){b.disabled=false;});
            return;
          }
          setProgress(total,total,tr(6));
          setBulkMessage(tr(7),'success');
          window.setTimeout(function(){window.location.reload();},900);
        }).catch(function(err){
          setBulkMessage(err.message,'error');
          document.querySelectorAll('.schr-bulk-run,#schr-bulk-refresh').forEach(function(b){b.disabled=false;});
        });
      }
      next();
    });
  }

  document.addEventListener('click',function(e){
    var run=e.target.closest('.schr-bulk-run');
    if(run){runBulk(run);return;}
    if(e.target.closest('#schr-bulk-refresh')) loadBulkStatus();
  });



  function toggleOnboardingConditionalFields(){
    var refCustom=document.querySelector('input[name="reference_mode"][value="custom"]');
    var refField=document.querySelector('[data-schr-condition="reference-custom"]');
    if(refField){
      var active=!!(refCustom && refCustom.checked);
      refField.classList.toggle('is-disabled',!active);
      var input=refField.querySelector('input'); if(input) input.disabled=!active;
    }
    var labelCustom=document.querySelector('input[name="label_mode"][value="custom"]');
    var labelField=document.querySelector('[data-schr-condition="label-custom"]');
    if(labelField){
      var labelActive=!!(labelCustom && labelCustom.checked);
      labelField.classList.toggle('is-disabled',!labelActive);
      var labelInput=labelField.querySelector('input'); if(labelInput) labelInput.disabled=!labelActive;
    }
  }

  function refreshOnboardingScopeCount(){
    var select=document.getElementById('catalog_scope');
    var note=document.getElementById('schr-scope-count');
    if(!select || !note || !window.SCHRBulk) return;
    note.textContent=tr(8);
    bulkApi('schr_onboarding_scope_count',{scope:select.value}).then(function(data){
      var count=Number(data.count||0);
      note.setAttribute('data-count',String(count));
      note.textContent=format(tr(32),[items(count)]);
    }).catch(function(){
      note.textContent=tr(9);
    });
  }

  document.addEventListener('change',function(e){
    if(e.target.matches('input[name="reference_mode"], input[name="label_mode"]')) toggleOnboardingConditionalFields();
    if(e.target.matches('#catalog_scope')) refreshOnboardingScopeCount();
  });

  document.addEventListener('DOMContentLoaded',function(){
    if(window.SCHRBulk && document.getElementById('schr-bulk-panel')) loadBulkStatus();
    toggleOnboardingConditionalFields();
  });


  function importApi(action,payload){
    if(!window.SCHRImport) return Promise.reject(new Error(tr(28)));
    var data=new URLSearchParams();
    data.append('action',action);
    data.append('nonce',window.SCHRImport.nonce);
    Object.keys(payload||{}).forEach(function(k){data.append(k,payload[k]);});
    return fetch(window.SCHRImport.ajaxUrl,{
      method:'POST',credentials:'same-origin',
      headers:{'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'},
      body:data.toString()
    }).then(function(r){return r.json();}).then(function(json){
      if(!json || !json.success) throw new Error((json&&json.data&&json.data.message)||tr(11));
      return json.data;
    });
  }

  function setImportMessage(id,text,tone){
    var el=document.getElementById(id); if(!el) return;
    el.className='schr-bulk-message'+(tone?' is-'+tone:''); el.textContent=text||''; if(text) announce(text);
  }
  function setNamedProgress(id,done,total,text){
    var box=document.getElementById(id); if(!box) return; box.hidden=false;
    var pct=total>0?Math.min(100,Math.round((done/total)*100)):100;
    var bar=box.querySelector('.schr-progress-track span');
    var label=box.querySelector('.schr-progress-text');
    if(bar) bar.style.width=pct+'%'; var progressText=text||(done+' / '+total+' ('+pct+'%)'); if(label) label.textContent=progressText; updateProgressA11y(box,pct,progressText);
  }

  function runImport(btn){
    var token=btn.getAttribute('data-token')||''; if(!token) return;
    var modeEl=document.querySelector('input[name="schr_import_mode"]:checked');
    var mode=modeEl?modeEl.value:'fill_missing';
    var warning=mode==='overwrite'
      ? tr(12)
      : tr(13);
    if(!window.confirm(warning)) return;
    btn.disabled=true;
    var offset=0,total=0,changed=0,skipped=0,errors=0;
    setImportMessage('schr-import-message',tr(14),'info');
    function next(){
      importApi('schr_import_apply',{token:token,mode:mode,offset:String(offset)}).then(function(data){
        offset=Number(data.offset||0); total=Number(data.total||0);
        changed+=Number(data.batch_changed||0); skipped+=Number(data.batch_skipped||0); errors+=Number(data.batch_errors||0);
        setNamedProgress('schr-import-progress',offset,total,offset+' / '+total+tr(4));
        if(!data.done){window.setTimeout(next,100);return;}
        setImportMessage('schr-import-message',format(tr(30),[changed,skipped,errors]),'success');
        setNamedProgress('schr-import-progress',total,total,tr(6));
        window.setTimeout(function(){window.location.href='admin.php?page=sidrena-cijena-hr&tab=import';},1200);
      }).catch(function(err){btn.disabled=false;setImportMessage('schr-import-message',err.message,'error');});
    }
    next();
  }

  function runRollback(btn){
    var token=btn.getAttribute('data-token')||''; if(!token) return;
    var msg=btn.getAttribute('data-confirm')||tr(29);
    if(!window.confirm(msg)) return;
    btn.disabled=true; var offset=0,total=0,changed=0;
    setImportMessage('schr-rollback-message',tr(18),'info');
    function next(){
      importApi('schr_import_rollback',{token:token,offset:String(offset)}).then(function(data){
        offset=Number(data.offset||0); total=Number(data.total||0); changed+=Number(data.batch_changed||0);
        setNamedProgress('schr-rollback-progress',offset,total,offset+' / '+total+tr(19));
        if(!data.done){window.setTimeout(next,100);return;}
        setImportMessage('schr-rollback-message',format(tr(31),[items(changed)]),'success');
        setNamedProgress('schr-rollback-progress',total,total,tr(6));
        window.setTimeout(function(){window.location.reload();},1000);
      }).catch(function(err){btn.disabled=false;setImportMessage('schr-rollback-message',err.message,'error');});
    }
    next();
  }

  document.addEventListener('click',function(e){
    var apply=e.target.closest('#schr-import-apply'); if(apply){runImport(apply);return;}
    var rollback=e.target.closest('#schr-import-rollback'); if(rollback){runRollback(rollback);return;}
  });



  // 0.8.1: compact section navigation on WordPress mobile admin.
  document.addEventListener('change',function(e){
    if(e.target && e.target.matches('#schr-tabs-mobile') && e.target.value){
      window.location.href=e.target.value;
    }
  });


  // 0.11.1: keep keyboard focus inside the plugin after a full admin-page navigation.
  // WordPress otherwise resets sequential focus to the admin bar/sidebar after reload.
  function schrFocusPluginNavigation(){
    var desktopActive=document.querySelector('.schr-tabs a[aria-current="page"]');
    var mobileNav=document.querySelector('#schr-tabs-mobile');
    var useMobile=window.matchMedia && window.matchMedia('(max-width: 782px)').matches;
    var target=(useMobile && mobileNav) ? mobileNav : desktopActive;
    if(!target) return;
    window.requestAnimationFrame(function(){
      try{target.focus({preventScroll:true});}catch(err){target.focus();}
    });
  }

  if(document.readyState==='loading'){
    document.addEventListener('DOMContentLoaded',schrFocusPluginNavigation,{once:true});
  }else{
    schrFocusPluginNavigation();
  }
})();
