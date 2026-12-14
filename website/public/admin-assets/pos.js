(() => {
    'use strict';
    const app = document.querySelector('#pos-app');
    if (!app) return;
    const $ = selector => app.querySelector(selector);
    const cart = new Map();
    const money = cents => new Intl.NumberFormat('en-CA', {style:'currency',currency:'CAD'}).format(cents / 100);
    const customerBusinessPrefix = customer => {
        const business = customer.account_type === 'business' ? String(customer.business_name || '').trim() : '';
        return business ? business+' · ' : '';
    };
    const checkout = $('#pos-checkout'), success = $('#pos-success'), form = $('#complete-sale');
    const deliveryCharge = $('#pos-delivery-charge'), deliveryChargeRow = $('#pos-delivery-charge-row');
    let deliveryOverrideCents = null, suggestedDeliveryCents = null, deliveryChargeTimer;
    const customerForm=$('#pos-customer-form');
    const addressPicker=form.querySelector('[data-delivery-address]').deliveryAddressPicker;
    const schedulePicker=form.querySelector('[data-delivery-schedule]').deliverySchedulePicker;
    let customerId=null, customerVersion=0, customerReady=false, orderDiscountBps=0, frozenReceipt=null, cashPaymentStatus=null;
    let quote = null, submitting = false, reviewing = false, pendingScans = 0, frozenPayload = null;
    let drafts=null, products=null, draftBusy=false, confirmingCustomer=false;
    let quoteSerial=0, activeReviewSerial=0, deliverySerial=0, deliveryTimer, deliveryOptionsDirty=false;
    const matrixDelivery=()=>app.dataset.matrix==='1' && $('#fulfillment').value==='delivery';
    let cameraControls, cameraGeneration = 0, lastCode = '', lastSeen = 0;
    const make = (tag, text, className) => {
        const node = document.createElement(tag);
        if (text !== undefined) node.textContent = text;
        if (className) node.className = className;
        return node;
    };
    function appendAlternateNames(container, product) {
        const seen = new Set([String(product.name || '').trim().toLocaleLowerCase()]);
        [['Subtitle', product.subtitle], ['Source', product.source_name]].forEach(([label, value]) => {
            const name = String(value || '').trim();
            if (!name || seen.has(name.toLocaleLowerCase())) return;
            seen.add(name.toLocaleLowerCase());
            const text = make('small', label+': '+name, 'pos-alternate-name');
            text.title = name;
            container.append(text);
        });
    }
    function feedback(message, error = false) {
        const node = $('#pos-feedback');
        node.textContent = message; node.hidden = false; node.classList.toggle('error', error);
    }
    async function request(url, body) {
        let response;
        try {
            response = await fetch(url, {method: body === undefined ? 'GET' : 'POST', credentials:'same-origin',
                headers:{Accept:'application/json',...(body instanceof FormData?{}:{'Content-Type':'application/json'}),'X-CSRF-TOKEN':app.dataset.csrf},
                ...(body === undefined ? {} : {body:body instanceof FormData?body:JSON.stringify(body)})});
        } catch (error) { throw new Error('Connection interrupted. Please try again.'); }
        let data;
        try { data = await response.json(); }
        catch (error) {
            const failure = new Error('The server could not confirm the request. Check your connection or sign-in session.');
            failure.status = response.status; throw failure;
        }
        if (!response.ok) {
            const failure = new Error(data.errors ? Object.values(data.errors).flat().join(' ') : (data.message || 'Request failed.'));
            failure.status = response.status; throw failure;
        }
        return data;
    }
    function customerGate(ready){
        customerReady=ready;
        if(!ready){
            $('#pos-customer-insights').hidden=true;
            setOrderDiscount(0);
        }
        products?.setEnabled();
        $('#review-sale').disabled=!ready||!cart.size;
        drafts?.refreshButtons();
    }
    function setOrderDiscount(basisPoints){
        orderDiscountBps=Number(basisPoints)||0;
        const label=$('#pos-customer-discount');
        label.hidden=orderDiscountBps<=0;
        label.textContent=label.hidden?'':MMCNumber.decimal(orderDiscountBps/100)+'% customer discount';
        updateSubtotal();
    }
    function renderDueOrders(orders){
        const list=$('#pos-dues-orders');
        list.replaceChildren();
        for(const order of orders){
            const row=make('li'), details=make('div');
            const reference=make(order.url?'a':'strong',order.number);
            if(order.url) Object.assign(reference,{href:order.url,target:'_blank',rel:'noopener'});
            details.append(reference,make('small',[order.date,order.status].filter(Boolean).join(' · ')));
            row.append(details,make('strong',money(order.balance_cents)));
            list.append(row);
        }
    }
    const duesDialog=$('#pos-dues');
    $('#pos-open-dues').onclick=()=>duesDialog.showModal();
    $('#pos-close-dues').onclick=()=>duesDialog.close();
    async function loadCustomerInsights(){
        const panel=$('#pos-customer-insights'), status=$('#pos-insights-status'), content=$('#pos-insights-content');
        const version=customerVersion;
        panel.hidden=false;
        content.hidden=true;
        status.hidden=false;
        status.textContent='Loading customer account…';
        const url=new URL(panel.dataset.url,location.href);
        url.searchParams.set('customer_id',customerId);
        try{
            const data=await request(url);
            if(version!==customerVersion || data.customer_id!==customerId || !customerReady) return;
            const profile=$('#pos-open-profile'), dues=data.last_month;
            $('#pos-available-credit').textContent=data.credit_enabled?money(data.available_credit_cents):'Not enabled';
            profile.hidden=!data.profile_url;
            if(data.profile_url) profile.href=data.profile_url;
            else profile.removeAttribute('href');
            $('#pos-open-dues').hidden=dues.amount_cents<=0;
            $('#pos-dues-warning-text').textContent=dues.label+' · '+money(dues.amount_cents)+' still due';
            $('#pos-dues-caption').textContent=money(dues.amount_cents)+' remaining on '+dues.count+' '+(dues.count===1?'order':'orders')+' placed in '+dues.label+' (Toronto time).';
            renderDueOrders(dues.orders);
            $('#pos-dues-note').textContent=dues.orders.length>0 && dues.count>dues.orders.length?'Showing '+dues.orders.length+' orders. Open the customer profile for the full list.':'';
            status.hidden=true;
            content.hidden=false;
        }catch(error){
            if(version===customerVersion && customerReady) status.textContent='Could not load customer account details. Select the customer again to retry.';
        }
    }
    const customerSelect=$('#pos-customer'), customerPicker=$('#pos-customer-picker'), customerToggle=$('#pos-customer-toggle');
    const customerSearch=$('#pos-customer-search'), customerMenu=$('#pos-customer-menu'), customerOptions=$('#pos-customer-options');
    const confirmCustomer=$('#confirm-customer');
    let customerMatches=[], activeCustomer=-1;
    const normalizeCustomer=value=>String(value).normalize('NFD').replace(/[\u0300-\u036f]/g,'').toLocaleLowerCase();
    function customerLabel(container,option){
        container.replaceChildren();
        if(option?.dataset.profile){
            const number='#'+option.value;
            const profile=JSON.parse(option.dataset.profile), business=profile.account_type==='business' ? String(profile.business_name||'').trim() : '';
            container.append(make('strong',number),document.createTextNode(' · '+(business||profile.name)));
            window.mmcBusinessCustomerIcon.append(container,profile.account_type);
            container.append(document.createTextNode((business?' · '+profile.name:'')+(profile.email?' — '+profile.email:'')+(profile.phone?' · '+profile.phone:'')));
        }else container.textContent=option?.textContent || 'Choose a customer…';
    }
    function syncCustomerPicker(){customerLabel($('#pos-customer-value'),customerSelect.selectedOptions[0]);}
    function highlightCustomer(index,scroll=false){
        activeCustomer=index;
        Array.from(customerOptions.children).forEach((node,i)=>node.classList.toggle('is-active',i===index));
        const active=customerOptions.children[index];
        if(active){
            customerSearch.setAttribute('aria-activedescendant',active.id);
            if(scroll)active.scrollIntoView({block:'nearest'});
        }else customerSearch.removeAttribute('aria-activedescendant');
    }
    function filterCustomers(){
        const term=normalizeCustomer(customerSearch.value.trim()), words=term.split(/\s+/).filter(Boolean);
        customerMatches=Array.from(customerSelect.options).filter(option=>{
            if(!option.dataset.profile)return false;
            const label=normalizeCustomer(option.textContent);
            if(words.every(word=>label.includes(word)))return true;
            const digits=term.replace(/\D/g,'');
            return digits.length>=3 && /^[\d\s()+.-]+$/.test(term)
                && String(JSON.parse(option.dataset.profile).phone || '').replace(/\D/g,'').includes(digits);
        });
        customerOptions.replaceChildren();
        customerMatches.forEach(option=>{
            const row=make('div',undefined,'pos-customer-option');
            row.id='pos-customer-option-'+option.value;row.dataset.value=option.value;row.setAttribute('role','option');
            row.setAttribute('aria-selected',String(option.value===customerSelect.value));
            customerLabel(row,option);customerOptions.append(row);
        });
        $('#pos-customer-empty').hidden=customerMatches.length>0;
        const selected=customerMatches.findIndex(option=>option.value===customerSelect.value);
        highlightCustomer(selected>=0?selected:(customerMatches.length?0:-1));
    }
    function closeCustomerPicker(focus=false){
        customerMenu.hidden=true;customerToggle.setAttribute('aria-expanded','false');customerSearch.setAttribute('aria-expanded','false');
        customerSearch.removeAttribute('aria-activedescendant');
        if(focus)customerToggle.focus();
    }
    function openCustomerPicker(){
        if(customerSelect.disabled)return;
        customerSearch.value='';filterCustomers();customerMenu.hidden=false;
        customerToggle.setAttribute('aria-expanded','true');customerSearch.setAttribute('aria-expanded','true');customerSearch.focus();
        highlightCustomer(activeCustomer,true);
    }
    function chooseCustomer(value, focusConfirmation=false){
        if(customerSelect.disabled)return;
        const changed=customerSelect.value!==value;customerSelect.value=value;syncCustomerPicker();closeCustomerPicker(!focusConfirmation);
        if(changed)customerSelect.dispatchEvent(new Event('change',{bubbles:true}));
        if(focusConfirmation)confirmCustomer.focus();
    }
    customerToggle.addEventListener('click',()=>customerMenu.hidden?openCustomerPicker():closeCustomerPicker());
    customerToggle.addEventListener('keydown',event=>{
        if(['ArrowDown','ArrowUp'].includes(event.key)){event.preventDefault();openCustomerPicker();}
    });
    customerSearch.addEventListener('input',filterCustomers);
    customerSearch.addEventListener('keydown',event=>{
        if(event.isComposing)return;
        if(['ArrowDown','ArrowUp'].includes(event.key)){
            event.preventDefault();if(!customerMatches.length)return;
            highlightCustomer((activeCustomer+(event.key==='ArrowDown'?1:-1)+customerMatches.length)%customerMatches.length,true);
        }else if(event.key==='Enter'){
            event.preventDefault();
            if(!event.repeat&&activeCustomer>=0)chooseCustomer(customerMatches[activeCustomer].value,true);
        }
    });
    confirmCustomer.addEventListener('keydown',event=>{
        if(event.key==='Enter'&&event.repeat)event.preventDefault();
    });
    customerOptions.addEventListener('click',event=>{const row=event.target.closest('[data-value]');if(row)chooseCustomer(row.dataset.value);});
    $('#pos-add-customer').addEventListener('click',()=>chooseCustomer('new'));
    customerPicker.addEventListener('keydown',event=>{
        if(event.key==='Escape'&&!customerMenu.hidden){event.preventDefault();event.stopPropagation();closeCustomerPicker(true);}
    });
    customerPicker.addEventListener('focusout',event=>{if(!customerPicker.contains(event.relatedTarget))closeCustomerPicker();});
    // Keep focus in the search box when selecting a result with a mouse.
    customerOptions.addEventListener('mousedown',event=>event.preventDefault());
    document.addEventListener('click',event=>{if(!customerPicker.contains(event.target))closeCustomerPicker();});
    $('#pos-customer-fallback').hidden=true;customerPicker.hidden=false;syncCustomerPicker();
    $('#pos-customer').addEventListener('change',()=>{
        syncCustomerPicker();
        resetDeliveryCharge();
        customerVersion++;stopCamera();customerGate(false);quote=null;products?.reset();
        const isNew=$('#pos-customer').value==='new';$('#pos-new-customer').hidden=!isNew;
        $('#pos-new-customer').querySelectorAll('input,select,textarea').forEach(el=>el.disabled=!isNew);
        customerForm.elements.first_name.required=isNew;customerForm.elements.email.required=isNew;customerForm.elements.phone.required=isNew;
        customerForm.elements.account_type.dispatchEvent(new Event('change'));
        confirmCustomer.textContent=isNew?'Create & select customer':'Use selected customer';
        $('#pos-customer-summary').textContent='Confirm customer to load the correct prices.';
    });
    customerForm.onsubmit=async event=>{
        event.preventDefault();if(confirmingCustomer||draftBusy||submitting||checkout.open||frozenPayload)return;
        const select=customerSelect;if(!select.value){feedback('Select a customer first.',true);return;}
        confirmingCustomer=true;
        confirmCustomer.disabled=true;select.disabled=true;customerToggle.disabled=true;customerSearch.disabled=true;closeCustomerPicker();customerGate(false);
        try{
            if(select.value==='new'){
                const result=await request(app.dataset.customerStore,Object.fromEntries(new FormData(customerForm)));
                const c=result.customer,option=new Option('#'+c.id+' · '+customerBusinessPrefix(c)+c.name+(c.email?' — '+c.email:'')+(c.phone?' · '+c.phone:''),c.id);
                option.dataset.profile=JSON.stringify(c);option.dataset.pending=result.pending?'1':'0';select.add(option);select.value=String(c.id);
                syncCustomerPicker();
                $('#pos-new-customer').hidden=true;$('#pos-new-customer').querySelectorAll('input,select,textarea').forEach(el=>el.disabled=true);
            }
            const option=select.selectedOptions[0];let profile=JSON.parse(option.dataset.profile);
            if(option.dataset.pending==='1')throw Error('Business account created/selected. Admin approval is required before placing an order.');
            const id=Number(select.value);
            const url=new URL(app.dataset.products,location.href);url.searchParams.set('customer_id',id);
            const data=await request(url);
            profile=data.customer||profile;option.dataset.profile=JSON.stringify(profile);
            if(cart.size){
                const reviewed=await request(app.dataset.quote,{customer_id:id,items:items(false),fulfillment:'pickup'});
                reviewed.items.forEach(line=>{
                    const cartLine=cart.get(line.id);
                    cartLine.unit_cents=line.unit_cents;
                    if(customerId!==id){
                        delete cartLine.price_override_cents;
                        delete cartLine.manual_discount_bps;
                    }
                });
            }
            customerId=id;customerVersion++;customerGate(true);setOrderDiscount(profile.order_discount_bps);quote=null;
            form.elements.customer_id.value=id;
            const parts=profile.name.split(' ');form.elements.first_name.value=parts.shift();form.elements.last_name.value=parts.join(' ');
            for(const key of ['email','phone'])form.elements[key].value=profile[key]||'';
            addressPicker.setCustomer(profile);
            deliveryOptionsDirty=true;form.elements.delivery_service.value='';
            const summary=$('#pos-customer-summary');
            summary.textContent=customerBusinessPrefix(profile)+profile.name;
            window.mmcBusinessCustomerIcon.append(summary,profile.account_type);
            summary.append(document.createTextNode(' · '+(profile.account_type==='business'?'Business':'Individual')+' pricing'+(cart.size?' · Cart prices updated':'')));
            confirmCustomer.textContent='Customer selected';
            products.show(data);renderCart();$('#product-search').focus();
            loadCustomerInsights();
            feedback('Customer selected. Search and scans now use '+profile.account_type+' prices.');
        }catch(error){feedback(error.message,true);$('#pos-customer-summary').textContent=error.message;}
        finally{confirmingCustomer=false;confirmCustomer.disabled=false;select.disabled=false;customerToggle.disabled=false;customerSearch.disabled=false;drafts?.refreshButtons();}
    };
    const items = (includeAdjustments=true) => Array.from(cart.values()).map(line => {
        const item={id:line.id,quantity:line.quantity};
        if(includeAdjustments && line.price_override_cents!=null) item.price_override_cents=line.price_override_cents;
        if(includeAdjustments && line.manual_discount_bps>0) item.manual_discount_bps=line.manual_discount_bps;
        return item;
    });
    function saleUnitPrice(line){
        const base=line.price_override_cents??line.unit_cents;
        return base-Math.round(base*(line.manual_discount_bps||0)/10000);
    }
    function updateSubtotal(){
        const subtotal=Array.from(cart.values()).reduce((total,line)=>total+line.quantity*saleUnitPrice(line),0);
        const discount=Math.round(subtotal*orderDiscountBps/10000);
        const showDiscount=orderDiscountBps>0 && cart.size>0;
        $('#pos-discount-breakdown').hidden=!showDiscount;
        $('#pos-subtotal-before-discount').textContent=money(subtotal);
        $('#pos-order-discount').textContent=money(discount?-discount:0);
        $('#pos-subtotal-label').textContent=showDiscount?'Discounted subtotal':'Product subtotal';
        $('#pos-subtotal').textContent=money(subtotal-discount);
    }
    function linePricingEditor(line, onUpdate){
        const editor=make('div',undefined,'pos-line-pricing');
        const priceLabel=make('label','Unit price (CAD)'), discountLabel=make('label','Discount (%)');
        const price=make('input',undefined,'form-control'), discount=make('input',undefined,'form-control');
        Object.assign(price,{type:'number',min:'0',max:'9999999.99',step:'0.01',inputMode:'decimal'});
        Object.assign(discount,{type:'number',min:'0',max:'100',step:'0.01',inputMode:'decimal'});
        price.setAttribute('aria-label','Unit price for '+line.name);
        discount.setAttribute('aria-label','Discount percent for '+line.name);
        const reset=make('button',undefined,'pos-line-reset');
        reset.type='button';
        reset.title='Reset price and discount';
        reset.setAttribute('aria-label','Reset price and discount for '+line.name);
        const resetIcon=make('i',undefined,'fas fa-undo');
        resetIcon.setAttribute('aria-hidden','true');
        reset.append(resetIcon);
        const sync=()=>{
            price.value=((line.price_override_cents??line.unit_cents)/100).toFixed(2);
            discount.value=String((line.manual_discount_bps||0)/100);
        };
        function update(){
            reset.hidden=line.price_override_cents==null && !line.manual_discount_bps;
            onUpdate();
        }
        price.oninput=()=>{
            if(!canEdit() || !price.validity.valid) return;
            const cents=price.value===''?null:Math.round(Number(price.value)*100);
            line.price_override_cents=cents===line.unit_cents?null:cents;
            update();
        };
        discount.oninput=()=>{
            if(!canEdit() || !discount.validity.valid) return;
            line.manual_discount_bps=Math.round(Number(discount.value)*100);
            update();
        };
        price.onblur=discount.onblur=sync;
        reset.onclick=()=>{
            if(!canEdit()) return;
            delete line.price_override_cents;
            delete line.manual_discount_bps;
            sync();
            update();
            price.focus();
        };
        reset.hidden=line.price_override_cents==null && !line.manual_discount_bps;
        priceLabel.append(price);
        discountLabel.append(discount);
        editor.append(priceLabel,discountLabel,reset);
        sync();
        return editor;
    }
    function canEdit() { return customerReady && !draftBusy && !checkout.open && !success.open && !reviewing && !submitting && !frozenPayload; }
    function renderCart() {
        const container = $('#pos-lines');
        container.replaceChildren();
        let count = 0;
        cart.forEach(line => {
            count += line.quantity;
            const row = make('div',undefined,'pos-line');
            const photo = make('div',undefined,'pos-line-photo');
            if(line.image){const img=make('img');img.src=line.image;img.alt=line.name;img.loading='lazy';img.onerror=()=>photo.replaceChildren(make('span','No image'));photo.append(img);}
            else photo.append(make('span','No image'));
            const description = make('div',undefined,'pos-line-description');
            description.append(make('h3',line.name));
            appendAlternateNames(description, line);
            const controls = make('div',undefined,'pos-line-controls');
            const unit=make('small',money(saleUnitPrice(line))+' each'+(line.uom?' · '+line.uom:''));
            const meta=make('div',undefined,'pos-line-meta');
            if(line.barcode) meta.append(make('small','Barcode: '+line.barcode));
            meta.append(unit);
            description.append(meta);
            const summary = make('div',undefined,'pos-line-summary');
            const total=make('strong',money(line.quantity * saleUnitPrice(line)),'pos-line-total');
            summary.append(total);
            const actions = make('div',undefined,'pos-line-actions');
            const minus = make('button','−'), plus = make('button','+'), remove = make('button','Remove','pos-remove');
            [minus,plus,remove].forEach(button => button.type = 'button');
            minus.setAttribute('aria-label','Reduce quantity of '+line.name);
            plus.setAttribute('aria-label','Increase quantity of '+line.name);
            const quantity = document.createElement('input');
            Object.assign(quantity,{type:'number',min:'1',max:'9999',step:'1',value:String(line.quantity)});
            quantity.setAttribute('aria-label','Quantity for '+line.name);
            minus.onclick = () => changeQuantity(line.id,line.quantity - 1);
            plus.onclick = () => changeQuantity(line.id,line.quantity + 1);
            quantity.onchange = () => { changeQuantity(line.id,Number(quantity.value)); quantity.value = String(cart.get(line.id)?.quantity || 1); };
            remove.onclick = () => { if(canEdit()){cart.delete(line.id);quote=null;renderCart();} };
            actions.append(minus,quantity,plus);
            summary.append(remove);
            const pricing=linePricingEditor(line,()=>{
                quote=null;
                unit.textContent=money(saleUnitPrice(line))+' each'+(line.uom?' · '+line.uom:'');
                total.textContent=money(line.quantity*saleUnitPrice(line));
                updateSubtotal();
            });
            const quantityRow=make('div',undefined,'pos-line-quantity-row');
            quantityRow.append(actions,summary);
            controls.append(pricing,quantityRow);
            row.append(photo,description,controls);
            container.append(row);
        });
        if (!cart.size) container.append(make('p','No products added yet.','pos-empty'));
        updateSubtotal();
        $('#pos-item-count').textContent = String(count);
        $('#review-sale').disabled = !customerReady || !cart.size || pendingScans > 0 || reviewing;
        drafts?.refreshButtons();
    }
    function changeQuantity(id, quantity) {
        if (!canEdit()) return;
        const line = cart.get(id);
        if (!Number.isInteger(quantity) || quantity < 1 || quantity > 9999) {
            feedback('Quantity must be between 1 and 9,999. Use Remove to delete an item.',true);return;
        }
        if (line.stock !== null && quantity > Number(line.stock)) {
            feedback('Available stock for '+line.name+': '+MMCNumber.decimal(line.stock,'quantity'),true);return;
        }
        line.quantity=quantity;quote=null;renderCart();
    }
    function add(product, amount=1) {
        if (!canEdit() || !Number.isInteger(amount) || amount<1 || amount>9999) return false;
        if (!product.active || product.unit_cents === null || product.unit_cents < 0) {
            feedback(product.name+' is inactive or has no selling price.',true);return false;
        }
        if (!cart.has(product.id) && cart.size >= 100) {feedback('A sale can contain up to 100 different products.',true);return false;}
        const quantity=(cart.get(product.id)?.quantity || 0)+amount;
        if (quantity > 9999 || (product.stock !== null && quantity > Number(product.stock))) {
            feedback('Not enough stock for '+product.name+'. Available: '+(product.stock === null ? '9,999 per sale' : MMCNumber.decimal(product.stock,'quantity')),true);return false;
        }
        const previous=cart.get(product.id);
        cart.set(product.id,{...product,quantity,price_override_cents:previous?.price_override_cents,manual_discount_bps:previous?.manual_discount_bps});quote=null;renderCart();
        feedback('Added '+product.name+' · quantity '+quantity);
        return true;
    }
    $('#clear-sale').onclick=()=>{if(canEdit() && cart.size && confirm('Clear all items from this unfinished sale?')){cart.clear();quote=null;resetDeliveryCharge();renderCart();}};
    $('#fulfillment').onchange=()=>{quote=null;resetDeliveryCharge();};
    function stopCamera(){
        cameraGeneration++;cameraControls?.stop();cameraControls=null;
        const video=$('#pos-video');
        if(video.srcObject)video.srcObject.getTracks().forEach(track=>track.stop());
        video.srcObject=null;$('#camera-area').hidden=true;$('#camera-start').disabled=false;
        lastCode='';lastSeen=0;
    }
    $('#camera-stop').onclick=stopCamera;
    $('#camera-start').onclick=async()=>{
        if(!canEdit())return;
        if(!window.isSecureContext || !navigator.mediaDevices?.getUserMedia){
            feedback('Camera scanning needs HTTPS (or localhost). You can still use a connected scanner or search.',true);return;
        }
        const generation=++cameraGeneration;$('#camera-start').disabled=true;$('#camera-area').hidden=false;
        try{
            const reader=new ZXingBrowser.BrowserMultiFormatReader(undefined,{delayBetweenScanAttempts:150,delayBetweenScanSuccess:250});
            const controls=await reader.decodeFromConstraints({video:{facingMode:{ideal:'environment'}},audio:false},$('#pos-video'),(result)=>{
                if(!result || generation!==cameraGeneration)return;
                const code=result.getText(),now=Date.now();
                const duplicate=code===lastCode && now-lastSeen<1800;
                lastCode=code;lastSeen=now;
                if(!duplicate)products.scan(code);
            });
            if(generation!==cameraGeneration)controls.stop();else cameraControls=controls;
        }catch(error){
            if(generation===cameraGeneration){stopCamera();feedback('Camera could not start. Allow camera access, or use the scanner/search field.',true);}
        }
    };
    function resetDeliveryCharge() {
        clearTimeout(deliveryChargeTimer);
        deliveryOverrideCents = suggestedDeliveryCents = null;
        deliveryCharge.value = '';
    }
    function clearTotalRows() {
        for (const row of [...$('#quote-totals').children]) {
            if (row !== deliveryChargeRow) row.remove();
        }
    }
    function fillQuote(data, editingCharge = false) {
        quote=data.quote;
        const current=form.elements.payment_method.value;form.elements.payment_method.replaceChildren();
        const labels={cash:'Cash',etransfer:'E-transfer',cheque:'Cheque',credit:'Customer Credit'};
        (data.allowed_methods||[]).forEach(m=>form.elements.payment_method.add(new Option(labels[m]||m,m)));
        if((data.allowed_methods||[]).includes(current))form.elements.payment_method.value=current;
        $('#pos-credit-warning').dataset.projected=data.credit_order_warning||'';$('#pos-credit-warning').dataset.current=data.credit_warning||'';configurePayment();
        suggestedDeliveryCents = data.suggested_delivery_cents ?? data.delivery;
        if(data.delivery_route?.delivery_service_name && form.elements.delivery_service.selectedOptions[0])form.elements.delivery_service.selectedOptions[0].textContent=data.delivery_route.delivery_service_name+(form.elements.delivery_service.selectedOptions[0].dataset.description?' ('+form.elements.delivery_service.selectedOptions[0].dataset.description+')':'')+' — '+money(suggestedDeliveryCents);
        const lines=$('#quote-lines');lines.replaceChildren();
        data.items.forEach(line=>{
            const row=make('div',undefined,'pos-quote-line'), amount=make('strong'), description=make('span',line.name+' × '+line.quantity);
            appendAlternateNames(description,line);
            if(line.price_override_cents!=null) description.append(make('small','Custom unit price '+money(line.price_override_cents),'pos-alternate-name'));
            if(line.discount_bps){
                const before=make('del',money(line.original_unit_cents*line.quantity));
                const hint=make('abbr',' · '+(line.discount_bps/100)+'% off');
                hint.title=line.manual_discount_bps?'Sale discount':'Customer product discount';
                hint.tabIndex=0;
                amount.append(before,hint,document.createElement('br'));
            }
            amount.append(document.createTextNode(money(line.unit_cents*line.quantity)));
            row.append(description,amount);
            lines.append(row);
        });
        const totals=$('#quote-totals');clearTotalRows();
        const discount=data.order_discount_cents||0;
        function totalRow(label, value, before = null) {
            const row=make('div');row.append(make('span',label),make('span',money(value)));totals.insertBefore(row,before);
        }
        if (discount) {
            totalRow('Product subtotal before overall discount', data.subtotal+discount, deliveryChargeRow);
            totalRow('Additional order discount', -discount, deliveryChargeRow);
        }
        totalRow(discount?'Discounted subtotal':'Product subtotal',data.subtotal,deliveryChargeRow);
        const pickup=$('#fulfillment').value==='pickup';
        deliveryChargeRow.hidden=deliveryCharge.disabled=pickup;
        if (pickup) totalRow('Pick up',data.delivery);
        else if (!editingCharge || document.activeElement!==deliveryCharge) deliveryCharge.value=(data.delivery/100).toFixed(2);
        if(data.delivery>0){
            totalRow('Delivery tax ('+MMCNumber.decimal(data.delivery_tax_percent)+'%)',data.delivery_tax);
            totalRow('Delivery incl. tax',data.delivery+data.delivery_tax);
        }
        totalRow('Product tax ('+MMCNumber.decimal(data.tax_percent)+'%)',data.product_tax);
        totalRow('Total (CAD)',data.total);
        $('#complete-button').textContent='Place order · '+money(data.total);
        $('#complete-button').disabled=false;
        $('#checkout-error').hidden=true;$('#refresh-quote').hidden=true;
    }
    function configurePayment(){
        const method=form.elements.payment_method.value,manual=['etransfer','cheque'].includes(method),credit=method==='credit';
        const pickup=$('#fulfillment').value==='pickup';
        const cashOption=form.elements.payment_method.querySelector('[value=cash]');
        if(cashOption) cashOption.textContent=pickup?'Cash on pickup':'Cash on delivery';
        form.elements.payment_status.disabled=method!=='cash';
        form.elements.payment_status.querySelector('[value=unpaid]').disabled=false;
        form.elements.payment_status.querySelector('[value=unpaid]').textContent=credit?'Unpaid · Line of Credit':manual?'Unpaid · Awaiting Admin Verification':'Unpaid · collect on '+($('#fulfillment').value==='pickup'?'pickup':'delivery');
        form.elements.payment_status.value=method==='cash'?(cashPaymentStatus ?? (pickup?'paid':'unpaid')):'unpaid';

        $('#pos-credit-warning').textContent=credit?($('#pos-credit-warning').dataset.projected||''):($('#pos-credit-warning').dataset.current||'');
    }
    form.elements.payment_method.addEventListener('change',configurePayment);
    form.elements.payment_status.addEventListener('change',()=>{if(form.elements.payment_method.value==='cash')cashPaymentStatus=form.elements.payment_status.value;});
    $('#fulfillment').addEventListener('change',()=>{cashPaymentStatus=null;configurePayment();});
    function configureDelivery(){
        const delivery=$('#fulfillment').value==='delivery';
        addressPicker.setDelivery(delivery,submitting||!!frozenPayload);
        schedulePicker.setDelivery(delivery,submitting||!!frozenPayload);
        form.elements.first_name.required=true;form.elements.phone.required=delivery;
        configurePayment();
        $('#customer-help').replaceChildren(...[...$('#pos-customer-summary').childNodes].map(node=>node.cloneNode(true)));
        $('#pos-delivery-choice').hidden=!matrixDelivery();
        form.elements.delivery_service.disabled=!matrixDelivery();form.elements.delivery_service.required=matrixDelivery();
    }
    function clearQuote(){
        quote=null;
        const lines=$('#quote-lines');
        lines.replaceChildren();
        cart.forEach(line=>{
            const row=make('div',undefined,'pos-quote-line'), description=make('span',line.name+' × '+line.quantity);
            appendAlternateNames(description,line);
            row.append(description,make('strong',money(saleUnitPrice(line)*line.quantity)));
            lines.append(row);
        });
        $('#complete-button').disabled=true;
        $('#complete-button').textContent='Complete sale';
        clearTotalRows();
        deliveryChargeRow.hidden=deliveryCharge.disabled=true;
        $('#quote-totals').append(make('p',matrixDelivery()?'Select a delivery service to calculate the total.':'Updating order total…'));
    }
    async function refreshDelivery(){
        if(draftBusy||!matrixDelivery()||frozenPayload||submitting)return;
        const serial=++deliverySerial;quoteSerial++;clearQuote();
        const select=form.elements.delivery_service,selected=select.value;select.disabled=true;
        const message=$('#pos-delivery-description');message.textContent='Checking delivery services…';
        if(!form.elements.postal_code.value){message.textContent='Enter the delivery postal code to see services and prices.';return;}
        try{
            const data=await request(app.dataset.deliveryOptions,{postal_code:form.elements.postal_code.value,country:form.elements.country.value});
            if(serial!==deliverySerial)return;
            select.replaceChildren(new Option('Choose a delivery service',''));
            data.services.forEach(s=>{const option=new Option(s.name+(s.description?' ('+s.description+')':'')+' — '+(s.amount_cents===null?'Unavailable':money(s.amount_cents)),s.code);option.disabled=s.amount_cents===null;option.dataset.notes=s.notes||'';option.dataset.description=s.description||'';select.add(option);});
            select.disabled=false;
            if(data.services.some(s=>s.code===selected&&s.amount_cents!==null))select.value=selected;
            deliveryOptionsDirty=false;
            message.textContent=data.from_postal+' (Zone '+data.from_zone+') → '+data.to_postal+' (Zone '+data.to_zone+')';
            $('#checkout-error').hidden=true;
            if(select.value)review();
        }catch(error){if(serial!==deliverySerial)return;message.textContent='';$('#checkout-error').textContent=error.message;$('#checkout-error').hidden=false;}
    }
    async function review(editingCharge = false){
        if(draftBusy || !customerReady || submitting || frozenPayload || !cart.size || pendingScans)return;
        stopCamera();if(!checkout.open)schedulePicker.refreshDefault();configureDelivery();if(!checkout.open)checkout.showModal();
        const serial=++quoteSerial;
        if(!editingCharge)clearQuote();
        if(matrixDelivery() && (deliveryOptionsDirty || !form.elements.postal_code.value || !form.elements.delivery_service.value)){refreshDelivery();return;}
        activeReviewSerial=serial;reviewing=true;renderCart();$('#review-sale').textContent='Checking prices & stock…';
        try{
            const destination=Object.fromEntries(['address','city','province','postal_code','country','delivery_address_type','delivery_service'].map(key=>[key,form.elements[key].value]));
            if ($('#fulfillment').value==='delivery' && deliveryOverrideCents!==null) destination.delivery_override_cents=deliveryOverrideCents;
            const data=await request(app.dataset.quote,{customer_id:customerId,items:items(),fulfillment:$('#fulfillment').value,...destination});
            if(serial!==quoteSerial)return;
            fillQuote(data,editingCharge);
            if(data.delivery_route?.delivery_service_name)$('#pos-delivery-description').textContent=data.delivery_route.delivery_from_postal+' (Zone '+data.delivery_route.delivery_from_zone+') → '+data.delivery_route.delivery_to_postal+' (Zone '+data.delivery_route.delivery_to_zone+') · '+data.delivery_route.delivery_service_name;
        }catch(error){if(serial===quoteSerial){$('#checkout-error').textContent=error.message;$('#checkout-error').hidden=false;$('#refresh-quote').hidden=false;}}
        finally{
            if(activeReviewSerial===serial){reviewing=false;renderCart();$('#review-sale').textContent='Review & Checkout →';}
        }
    }
    form.addEventListener('delivery-address-change',event=>{
        if(draftBusy||frozenPayload||submitting||$('#fulfillment').value!=='delivery')return;
        quoteSerial++;deliverySerial++;clearQuote();clearTimeout(deliveryTimer);
        const rateChange=!event.detail.field||['postal_code','country'].includes(event.detail.field);
        if(rateChange)resetDeliveryCharge();
        else clearTimeout(deliveryChargeTimer);
        deliveryOptionsDirty=deliveryOptionsDirty||rateChange;
        if(matrixDelivery()&&deliveryOptionsDirty)form.elements.delivery_service.disabled=true;
        deliveryTimer=setTimeout(matrixDelivery()&&deliveryOptionsDirty?refreshDelivery:review,350);
    });
    deliveryCharge.addEventListener('input',()=>{
        clearTimeout(deliveryChargeTimer);
        quoteSerial++;quote=null;
        $('#complete-button').disabled=true;
        const valid=deliveryCharge.validity.valid;
        $('#complete-button').textContent=valid?'Updating order total…':'Complete sale';
        $('#checkout-error').textContent=valid?'':'Enter a delivery charge between $0.00 and $9,999,999.99 with up to two decimal places.';
        $('#checkout-error').hidden=valid;
        $('#refresh-quote').hidden=true;
        const cents=valid?Math.round(deliveryCharge.valueAsNumber*100):null;
        deliveryOverrideCents=cents===suggestedDeliveryCents?null:cents;
        if(valid)deliveryChargeTimer=setTimeout(()=>{if(checkout.open)review(true);},250);
        drafts?.refreshButtons();
    });
    form.elements.delivery_service.addEventListener('change',()=>{resetDeliveryCharge();review();});
    $('#review-sale').onclick=()=>review();
    $('#refresh-quote').onclick=()=>review();
    $('#close-checkout').onclick=()=>{if(!submitting&&!frozenPayload)checkout.close();};
    checkout.addEventListener('cancel',event=>{if(draftBusy||submitting||frozenPayload)event.preventDefault();});
    checkout.addEventListener('close',()=>{
        if(checkout.open)return;
        clearTimeout(deliveryChargeTimer);clearTimeout(deliveryTimer);
        quoteSerial++;deliverySerial++;
    });
    function lockForm(lock){
        form.querySelectorAll('input,select,textarea').forEach(input=>input.disabled=lock || !!input.closest('[data-business-fields][hidden]') || (input.name==='delivery_service'&&!matrixDelivery()));
        deliveryCharge.disabled=lock||deliveryChargeRow.hidden;
        addressPicker.setDelivery($('#fulfillment').value==='delivery',lock);
        schedulePicker.setDelivery($('#fulfillment').value==='delivery',lock);
        $('#close-checkout').disabled=lock;
        if(!lock)configurePayment();
    }
    form.onsubmit=async event=>{
        event.preventDefault();if(draftBusy||submitting||!quote)return;
        if(!window.confirm('Are you sure you want to proceed with the order?'))return;
        if(!frozenPayload){frozenPayload={...Object.fromEntries(new FormData(form)),...(drafts?.checkoutFields()||{}),customer_id:customerId,payment_status:form.elements.payment_method.value==='cash'?form.elements.payment_status.value:'unpaid',quote};frozenReceipt=$('#pos-transfer-file').files[0]||null;}
        submitting=true;lockForm(true);$('#complete-button').disabled=true;$('#checkout-error').hidden=true;$('#refresh-quote').hidden=true;
        drafts?.refreshButtons();
        try{
            const data=await request(app.dataset.store,frozenPayload);
            let uploadMessage='';
            if(['etransfer','cheque'].includes(data.payment_method) && frozenReceipt){
                const upload=new FormData();upload.append('revision',data.revision);upload.append('receipt',frozenReceipt);
                try{await request(data.receipt_url,upload);uploadMessage='Receipt submitted — awaiting admin verification.';}
                catch(error){uploadMessage='Order saved. Receipt was not uploaded: '+error.message+' Use View order to upload it.';}
            }
            frozenReceipt=null;frozenPayload=null;cart.clear();quote=null;resetDeliveryCharge();checkout.close();renderCart();
            $('#success-number').textContent=data.number;$('#success-total').textContent=money(data.total);
            $('#success-heading').textContent=data.status==='Completed'?'Sale completed':'Order saved';
            $('#success-status').textContent=uploadMessage||data.status+' · '+data.payment_status_label;
            $('#saved-order-link').href=data.order_url;
            $('#delivery-form-link').href=data.delivery_form_url;
            $('#receipt-link').href=data.print_url;$('#receipt-link').textContent=data.payment_status==='paid'?'Print receipt / PDF':'Print order / PDF';success.showModal();form.reset();cashPaymentStatus=null;customerForm.reset();customerId=null;customerVersion++;customerGate(false);$('#pos-new-customer').hidden=true;$('#pos-new-customer').querySelectorAll('input,select,textarea').forEach(el=>el.disabled=true);$('#pos-customer-summary').textContent='Select a customer to start the next sale.';$('#pos-results').replaceChildren();
            syncCustomerPicker();closeCustomerPicker();products.reset();$('#pos-feedback').hidden=true;
            drafts?.placed();
        }catch(error){
            const certain=[401,403,419,422].includes(error.status);
            if(certain){frozenPayload=null;quote=null;lockForm(false);$('#refresh-quote').hidden=error.status!==422;}
            $('#checkout-error').textContent=certain?error.message:error.message+' The sale may already be saved. Use Retry confirmation below; it will reuse this sale reference and will not deduct stock twice.';
            $('#checkout-error').hidden=false;
            $('#complete-button').textContent=certain?'Complete sale':'Retry confirmation';
        }finally{submitting=false;$('#complete-button').disabled=!quote&&!frozenPayload;if(!frozenPayload)lockForm(false);drafts?.refreshButtons();}
    };
    $('#new-sale').onclick=()=>{success.close();customerToggle.focus();};
    success.addEventListener('close',()=>{customerToggle.focus();drafts?.refreshButtons();});
    function resetDraftCart(){
        resetDeliveryCharge();
        stopCamera();products?.reset();clearTimeout(deliveryTimer);quoteSerial++;deliverySerial++;customerVersion++;
        cart.clear();quote=null;customerId=null;cashPaymentStatus=null;form.reset();customerForm.reset();
        $('#fulfillment').value='pickup';
        // Reset choices that fillQuote may have restricted for a previous customer.
        form.elements.payment_method.replaceChildren(...Object.entries({cash:'Cash',etransfer:'E-transfer',cheque:'Cheque',credit:'Customer Credit'}).map(([value,label])=>new Option(label,value)));
        form.elements.delivery_service.replaceChildren(new Option('Enter postal code first',''));deliveryOptionsDirty=true;
        addressPicker.setCustomer({});addressPicker.setDelivery(false);schedulePicker.setDelivery(false);
        $('#pos-new-customer').hidden=true;$('#pos-new-customer').querySelectorAll('input,select,textarea').forEach(el=>el.disabled=true);
        $('#pos-customer-summary').textContent='Select a customer or create one to start.';$('#confirm-customer').textContent='Use selected customer';
        $('#pos-results').replaceChildren();$('#quote-lines').replaceChildren();clearTotalRows();deliveryChargeRow.hidden=deliveryCharge.disabled=true;
        $('#checkout-error').hidden=true;$('#pos-feedback').hidden=true;
        syncCustomerPicker();closeCustomerPicker();customerGate(false);renderCart();checkout.close();
    }
    products=window.MmcPosProducts(app,{
        canEdit,ready:()=>customerReady,customerId:()=>customerId,request,add,feedback,
        busy(value){pendingScans+=value?1:-1;renderCart();},openDetails:stopCamera
    });
    if(app.dataset.drafts)drafts=window.MmcPosDrafts(app,{
        canSave:()=>customerReady&&!!customerId&&cart.size>0&&!confirmingCustomer&&!reviewing&&!submitting&&!frozenPayload&&!pendingScans&&!success.open&&(!checkout.open||deliveryCharge.disabled||deliveryCharge.validity.valid),
        blocked:()=>confirmingCustomer||reviewing||submitting||!!frozenPayload||pendingScans>0||success.open,
        hasCart:()=>cart.size>0,
        setBusy(value){
            draftBusy=value;customerForm.inert=value;$('.pos-layout').inert=value;form.inert=value;
            if(value){stopCamera();quoteSerial++;deliverySerial++;clearTimeout(deliveryTimer);}
        },
        capture:()=>({customer_id:customerId,items:items(),fulfillment:$('#fulfillment').value,stage:checkout.open?'checkout':'cart',...products.snapshot(),
            checkout:{...Object.fromEntries(['phone','order_channel','notes','payment_method','payment_status','delivery_service'].map(key=>[key,form.elements[key].value])),
                ...(deliveryOverrideCents!==null?{delivery_override_cents:deliveryOverrideCents}:{})},
            address:addressPicker.snapshot(),schedule:schedulePicker.snapshot()}),
        receipt:()=>$('#pos-transfer-file').files[0]||null,
        reset:resetDraftCart,
        feedback(message,error=false){feedback(message,error);if(checkout.open&&error){$('#checkout-error').textContent=message;$('#checkout-error').hidden=false;}},
        async restore(loaded,receipt){
            resetDraftCart();await Promise.resolve(); // Let the delivery-date reset handler finish first.
            const state=loaded.payload,profile=loaded.customer;
            if(profile){
                let option=[...customerSelect.options].find(o=>o.value===String(profile.id));
                if(!option){option=new Option('#'+profile.id+' · '+customerBusinessPrefix(profile)+profile.name,profile.id);customerSelect.add(option);}
                option.dataset.profile=JSON.stringify(profile);customerSelect.value=String(profile.id);syncCustomerPicker();
                customerId=profile.id;form.elements.customer_id.value=profile.id;
                const parts=profile.name.split(' ');form.elements.first_name.value=parts.shift();form.elements.last_name.value=parts.join(' ');form.elements.email.value=profile.email||'';
                addressPicker.setCustomer(profile);customerGate(true);setOrderDiscount(profile.order_discount_bps);
                const summary=$('#pos-customer-summary');summary.textContent=customerBusinessPrefix(profile)+profile.name;
                window.mmcBusinessCustomerIcon.append(summary,profile.account_type);$('#confirm-customer').textContent='Customer selected';
                loadCustomerInsights();
            }else $('#pos-customer-summary').textContent='The saved customer is unavailable. Select a customer to continue.';
            state.items.forEach(line=>cart.set(line.id,{...line,stock:null}));
            $('#fulfillment').value=state.fulfillment;products.restore(state,profile);
            if(state.fulfillment==='delivery')deliveryOverrideCents=state.checkout.delivery_override_cents??null;
            for(const key of ['phone','notes','payment_method','payment_status'])form.elements[key].value=state.checkout[key]||'';
            form.elements.order_channel.value=state.checkout.order_channel||'in_person';
            cashPaymentStatus=state.checkout.payment_method==='cash'?state.checkout.payment_status:null;
            if(state.checkout.delivery_service)form.elements.delivery_service.add(new Option(state.checkout.delivery_service,state.checkout.delivery_service));
            form.elements.delivery_service.value=state.checkout.delivery_service||'';
            addressPicker.restore(state.address);schedulePicker.restore(state.schedule);configureDelivery();
            if(receipt){const transfer=new DataTransfer();transfer.items.add(receipt);$('#pos-transfer-file').files=transfer.files;}
            renderCart();
        },
        afterRestore(stage){if(stage==='checkout')review();products.reload();}
    });
    window.addEventListener('beforeunload',event=>{stopCamera();if(cart.size||frozenPayload){event.preventDefault();event.returnValue='';}});
    window.addEventListener('pagehide',stopCamera);
    document.addEventListener('visibilitychange',()=>{if(document.hidden)stopCamera();});
    customerGate(false);$('#pos-new-customer').querySelectorAll('input,select,textarea').forEach(el=>el.disabled=true);renderCart();
    const requestedCustomer=new URLSearchParams(location.search).get('customer_id');
    if(requestedCustomer && [...customerSelect.options].some(option=>option.value===requestedCustomer && option.dataset.profile)){
        customerSelect.value=requestedCustomer;customerSelect.dispatchEvent(new Event('change',{bubbles:true}));
        confirmCustomer.focus();
    }else if(!customerSelect.value)openCustomerPicker();
})();
