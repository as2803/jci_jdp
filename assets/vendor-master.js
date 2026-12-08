(() => {
  const vendorForm = document.getElementById('vendor-master-form');
  const csrf = vendorForm?.querySelector('input[name="_csrf"]')?.value || '';
  const gstin = document.getElementById('vendor-gstin');
  const pan = document.getElementById('vendor-pan');
  const panHint = document.getElementById('gstin-pan-hint');
  if (gstin && pan) {
    const syncPan = () => {
      gstin.value = gstin.value.toUpperCase().replace(/\s+/g, '');
      const match = gstin.value.match(/^[0-9]{2}([A-Z]{5}[0-9]{4}[A-Z])[A-Z0-9]Z[A-Z0-9]$/);
      if (match) { pan.value = match[1]; if (panHint) panHint.firstChild.textContent = 'PAN extracted from GSTIN. '; }
    };
    gstin.addEventListener('input', syncPan);
    syncPan();
  }

  if (vendorForm) {
    const phone = document.getElementById('vendor-phone');
    const account = document.getElementById('vendor-bank-account');
    const ifscField = document.getElementById('vendor-ifsc');
    const validateVendorFields = () => {
      if (phone) {
        const value = phone.value.trim();
        phone.setCustomValidity(value && !/^[6-9][0-9]{9}$/.test(value)
          ? 'Enter a valid 10-digit phone number.' : '');
      }
      if (account) account.setCustomValidity(account.value && !/^[0-9]{9,18}$/.test(account.value)
        ? 'Bank account number must contain 9 to 18 digits.' : '');
      if (gstin) gstin.setCustomValidity(gstin.value && !/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][A-Z0-9]Z[A-Z0-9]$/.test(gstin.value)
        ? 'Enter a valid 15-character GSTIN.' : '');
      if (pan) pan.setCustomValidity(pan.value && !/^[A-Z]{5}[0-9]{4}[A-Z]$/.test(pan.value.toUpperCase())
        ? 'PAN must use the format ABCDE1234F.' : '');
      if (ifscField) ifscField.setCustomValidity(ifscField.value && !/^[A-Z]{4}0[A-Z0-9]{6}$/.test(ifscField.value.toUpperCase())
        ? 'IFSC must contain 11 characters, for example ABCD0123456.' : '');
    };
    [phone,account].filter(Boolean).forEach(field => field.addEventListener('input',() => {
      field.value = field.value.replace(/\D/g,'').slice(0,field === phone ? 10 : 18);
      validateVendorFields();
    }));
    [gstin,pan,ifscField].filter(Boolean).forEach(field => field.addEventListener('input',validateVendorFields));
    vendorForm.addEventListener('submit',validateVendorFields);
    validateVendorFields();
  }

  const pin = document.getElementById('vendor-pin');
  const pinStatus = document.getElementById('vendor-pin-status');
  const state = document.getElementById('vendor-state');
  const district = document.getElementById('vendor-district');
  const postOffice = document.getElementById('vendor-post-office');
  if (pin && pinStatus) {
    let timer, controller, lastPin = '';
    const lookupPin = async () => {
      const code = pin.value.trim();
      if (!/^[1-9][0-9]{5}$/.test(code)) { if (code) pinStatus.textContent = 'Enter a valid six-digit Indian PIN code.'; return; }
      if (code === lastPin) return;
      lastPin = code;
      controller?.abort(); controller = new AbortController();
      pinStatus.textContent = 'Finding district, state and post offices…';
      try {
        const response = await fetch(`${pin.dataset.lookupUrl}?pin=${encodeURIComponent(code)}`, {headers:{Accept:'application/json'},signal:controller.signal});
        const result = await response.json();
        if (!response.ok || !result.success || !result.post_offices?.length) throw new Error(result.message || 'No postal locations found for this PIN.');
        const offices = result.post_offices;
        const previous = postOffice?.value || '';
        if (state) {
          const postalState = offices[0].state || '';
          let stateOption = [...state.options].find(option => option.value.toLowerCase() === postalState.toLowerCase());
          if (!stateOption && postalState) { stateOption = new Option(postalState, postalState); state.add(stateOption); }
          state.value = postalState;
        }
        if (district) district.value = offices[0].district || '';
        if (postOffice) {
          postOffice.replaceChildren(new Option('Select post office', ''));
          offices.forEach(item => postOffice.add(new Option(item.office_name, item.office_name)));
          postOffice.value = offices.some(item => item.office_name === previous) ? previous : (offices.length === 1 ? offices[0].office_name : '');
        }
        pinStatus.textContent = `${offices.length} post offices found. Choose the correct locality.`;
      } catch (error) {
        if (error.name !== 'AbortError') { pinStatus.textContent = error.message || 'PIN lookup failed; enter the location manually.'; lastPin = ''; }
      }
    };
    pin.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(lookupPin, 350); });
    pin.addEventListener('blur', lookupPin);
    if (pin.value.trim().length === 6) lookupPin();
  }


  const bankButton = document.getElementById('vendor-bank-verify');
  const bankStatus = document.getElementById('vendor-bank-status');
  if (bankButton && bankStatus) {
    bankButton.addEventListener('click', async () => {
      if (!window.confirm('This submits the vendor’s saved account number and IFSC to Setu for account verification. Penny-drop may send ₹1. Continue only with the vendor’s authorization.')) return;
      bankButton.disabled = true; bankStatus.textContent = 'Verifying bank account…';
      try {
        const body = new URLSearchParams({_csrf:csrf,vendor_id:bankButton.dataset.vendorId,confirm_penny_drop:'yes'});
        const response = await fetch(bankButton.dataset.lookupUrl,{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body});
        const result = await response.json();
        if (!response.ok) throw new Error(result.message || 'Bank verification failed.');
        bankStatus.textContent = result.message + (result.name ? ` Bank name: ${result.name}.` : '');
        bankStatus.dataset.state = result.verified ? 'valid' : 'error';
      } catch (error) { bankStatus.textContent = error.message || 'Bank verification is unavailable.'; bankStatus.dataset.state = 'error'; }
      finally { bankButton.disabled = false; }
    });
  }

  const ifsc = document.getElementById('vendor-ifsc');
  const status = document.getElementById('ifsc-lookup-status');
  const bankName = document.getElementById('vendor-bank-name');
  const branch = document.getElementById('vendor-bank-branch');
  if (ifsc && status) {
    let controller;
    ifsc.addEventListener('blur', async () => {
    const code = ifsc.value.trim().toUpperCase(); ifsc.value = code;
    if (!code) return;
    if (!/^[A-Z]{4}0[A-Z0-9]{6}$/.test(code)) { status.textContent = 'Enter a valid 11-character IFSC code.'; status.dataset.state = 'error'; return; }
    controller?.abort(); controller = new AbortController(); const timeout = setTimeout(() => controller.abort(), 8000);
    status.textContent = 'Checking IFSC…'; status.dataset.state = 'loading';
    try {
      const response = await fetch(`https://ifsc.razorpay.com/${encodeURIComponent(code)}`,{headers:{Accept:'application/json'},signal:controller.signal});
      if (!response.ok) throw new Error('IFSC not found');
      const data = await response.json(); if ((data.IFSC||'').toUpperCase() !== code || !data.BANK) throw new Error('IFSC not found');
      if (bankName) bankName.value = data.BANK; if (branch) branch.value = data.BRANCH || '';
      const location = [data.CITY || data.CENTRE,data.STATE].filter(Boolean).join(', ');
      status.textContent = `IFSC verified · ${data.BANK}${data.BRANCH ? ` · ${data.BRANCH}` : ''}${location ? ` · ${location}` : ''}`; status.dataset.state = 'valid';
    } catch (error) { status.textContent = error.name === 'AbortError' ? 'IFSC lookup timed out. Check the code or try again.' : 'IFSC was not found. Verify the code or check your internet connection.'; status.dataset.state = 'error'; }
    finally { clearTimeout(timeout); }
    });
  }

  const customerForm = document.getElementById('customer-master-form');
  if (customerForm) {
    const type = document.getElementById('customer-type');
    const gstinField = document.getElementById('customer-gstin');
    const panField = document.getElementById('customer-pan');
    const phoneField = document.getElementById('customer-phone');
    const gstinHint = document.getElementById('customer-gstin-hint');
    const updateCustomerRules = () => {
      const retail = type?.value === 'Retail';
      if (gstinField) gstinField.required = !retail;
      if (panField) panField.required = !retail;
      if (phoneField) phoneField.required = retail;
      if (panField) panField.readOnly = !retail;
      if (gstinHint) gstinHint.textContent = retail
        ? 'GSTIN and PAN are optional for retail customers.'
        : 'GSTIN and matching PAN are required for this customer type.';
    };
    const validateCustomerFields = () => {
      updateCustomerRules();
      if (gstinField) gstinField.value = gstinField.value.toUpperCase().replace(/\s+/g, '');
      if (panField) panField.value = panField.value.toUpperCase().replace(/\s+/g, '');
      const gstinValue = gstinField?.value || '';
      const gstMatch = gstinValue.match(/^[0-9]{2}([A-Z]{5}[0-9]{4}[A-Z])[A-Z0-9]Z[A-Z0-9]$/);
      if (gstMatch && panField) panField.value = gstMatch[1];
      if (gstinField) gstinField.setCustomValidity(gstinValue && !gstMatch
        ? 'Enter a valid 15-character GSTIN.' : '');
      if (panField) {
        const panValue = panField.value;
        const requiredPan = type?.value !== 'Retail';
        const invalidPan = panValue && !/^[A-Z]{5}[0-9]{4}[A-Z]$/.test(panValue);
        const mismatch = gstMatch && panValue && panValue !== gstMatch[1];
        panField.setCustomValidity(invalidPan ? 'Enter a valid PAN.' : (mismatch ? 'PAN must match the PAN embedded in GSTIN.' : ''));
        if (requiredPan && gstMatch) panField.value = gstMatch[1];
      }
      if (phoneField) {
        const phone = phoneField.value;
        phoneField.setCustomValidity(phone && !/^[6-9][0-9]{9}$/.test(phone)
          ? 'Enter a valid 10-digit mobile number.' : '');
      }
    };
    phoneField?.addEventListener('input', () => {
      phoneField.value = phoneField.value.replace(/\D/g, '').slice(0, 10);
      validateCustomerFields();
    });
    [type, gstinField, panField].filter(Boolean).forEach(field =>
      field.addEventListener(field === type ? 'change' : 'input', validateCustomerFields));
    customerForm.addEventListener('submit', validateCustomerFields);
    validateCustomerFields();

    const pin = document.getElementById('customer-pin');
    const pinStatus = document.getElementById('customer-pin-status');
    const stateField = document.getElementById('customer-state');
    const districtField = document.getElementById('customer-district');
    const postOfficeField = document.getElementById('customer-post-office');
    if (pin && pinStatus) {
      let timer, controller, lastPin = '';
      const lookupCustomerPin = async () => {
        const value = pin.value.trim();
        if (!/^[1-9][0-9]{5}$/.test(value)) {
          if (value) pinStatus.textContent = 'Enter a valid six-digit Indian PIN code.';
          return;
        }
        if (value === lastPin) return;
        lastPin = value;
        controller?.abort(); controller = new AbortController();
        pinStatus.textContent = 'Looking up postal locations…';
        try {
          const response = await fetch(`${pin.dataset.lookupUrl}?pin=${encodeURIComponent(value)}`, {
            headers: {Accept: 'application/json'}, signal: controller.signal
          });
          const data = await response.json();
          if (!response.ok || !data.success || !data.post_offices?.length) {
            throw new Error(data.message || 'No postal location was found for this PIN.');
          }
          const offices = data.post_offices;
          if (stateField) {
            const stateName = offices[0].state || '';
            let option = [...stateField.options].find(item => item.value.toLowerCase() === stateName.toLowerCase());
            if (!option && stateName) { option = new Option(stateName, stateName); stateField.add(option); }
            stateField.value = stateName;
          }
          if (districtField) districtField.value = offices[0].district || '';
          if (postOfficeField) {
            const previous = postOfficeField.value;
            postOfficeField.replaceChildren(new Option('Select post office', ''));
            offices.forEach(item => postOfficeField.add(new Option(item.office_name, item.office_name)));
            postOfficeField.value = offices.some(item => item.office_name === previous)
              ? previous : (offices.length === 1 ? offices[0].office_name : '');
          }
          pinStatus.textContent = `${offices.length} post offices found. Choose the correct locality.`;
        } catch (error) {
          if (error.name !== 'AbortError') {
            pinStatus.textContent = error.message || 'PIN lookup failed; enter location details manually.';
            lastPin = '';
          }
        }
      };
      pin.addEventListener('input', () => {
        pin.value = pin.value.replace(/\D/g, '').slice(0, 6);
        lastPin = ''; clearTimeout(timer); timer = setTimeout(lookupCustomerPin, 350);
      });
      pin.addEventListener('blur', lookupCustomerPin);
      if (pin.value.trim().length === 6) lookupCustomerPin();
    }
  }
})();
