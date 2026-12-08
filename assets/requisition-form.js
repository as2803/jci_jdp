(() => {
    const data = JSON.parse(document.getElementById('requisition-data').textContent);
    const office = document.getElementById('requisition-office');
    const note = document.getElementById('requisition-route-note');
    const submit = document.getElementById('submit-requisition');
    const approvalOffice = document.getElementById('requisition-approval-office');
    const approver = document.getElementById('requisition-approver');
    const approverDetails = document.getElementById('requisition-approver-details');
    const higherOffices = document.getElementById('requisition-higher-offices');

    function showApprovers(selected = '') {
        const group = (data.routes[office.value] || []).find((item) => String(item.id) === approvalOffice.value);
        const people = group?.people || [];
        approver.replaceChildren(new Option('Select an approving authority', ''),
            ...people.map((person) => new Option(person.label, person.id)));
        if (people.some((person) => String(person.id) === String(selected))) {
            approver.value = String(selected);
        }
        approver.disabled = !people.length;
        showApproverDetails();
    }

    function showApproverDetails() {
        const group = (data.routes[office.value] || []).find((item) => String(item.id) === approvalOffice.value);
        const person = group?.people.find((item) => String(item.id) === approver.value);
        approverDetails.textContent = person ? person.role + ' · Work email: ' + person.email : '';
        approverDetails.hidden = !person;
        submit.disabled = !person;
    }

    function showHigherOffices(groups) {
        if (!higherOffices) return;
        const list = groups.map((group) => {
            const section = document.createElement('details');
            section.open = true;
            const heading = document.createElement('summary');
            const level = group.level === 2 ? 'Reporting Regional Office' : 'Head Office';
            heading.textContent = level + ' · ' + group.code + ' · ' + group.name;
            section.append(heading);
            if (group.people.length) {
                const officials = document.createElement('ul');
                group.people.forEach((person) => {
                    const row = document.createElement('li');
                    row.textContent = person.label + ' · ' + person.role + ' · ' + person.email;
                    officials.append(row);
                });
                section.append(officials);
            } else {
                const message = document.createElement('p');
                message.textContent = 'No eligible official is currently configured for this office.';
                section.append(message);
            }
            return section;
        });
        higherOffices.replaceChildren(...list);
    }

    function showApprovingOffices(selectedOffice = '', selectedApprover = '') {
        const groups = data.routes[office.value] || [];
        const available = groups.filter((group) => group.people.length);
        const options = groups.map((group) => {
            const option = new Option(group.code + ' · ' + group.name, group.id);
            option.disabled = !group.people.length;
            return option;
        });
        approvalOffice.replaceChildren(new Option('Select an approving office', ''), ...options);
        approvalOffice.disabled = !available.length;
        const selected = available.find((group) => String(group.id) === String(selectedOffice));
        const onlyOffice = selected || (available.length === 1 ? available[0] : null);
        if (onlyOffice) {
            approvalOffice.value = String(onlyOffice.id);
        }

        const chain = data.reportingLines[office.value] || [];
        if (!office.value) {
            note.textContent = 'Select the requesting office to see its approving authorities.';
        } else if (!groups.length) {
            note.textContent = 'This office needs an active reporting line to Head Office in Organization & locations.';
        } else if (!available.length) {
            note.textContent = !higherOffices && chain.length > 1
                ? 'No eligible approving authority is configured. Check for an available Regional Manager or a Head Office Deputy Manager or above with Procurement approval permission.'
                : 'No eligible approving authority is available in the listed offices. Check User management.';
        } else {
            note.textContent = 'Reporting line: ' + chain.join(' → ');
            if (!higherOffices && onlyOffice && onlyOffice.level === 1 && chain.length === 3) {
                note.textContent += '. Head Office fallback is available.';
            }
        }
        showApprovers(selectedApprover);
        showHigherOffices(groups);
    }

    office.addEventListener('change', () => showApprovingOffices());
    approvalOffice.addEventListener('change', () => showApprovers());
    approver.addEventListener('change', showApproverDetails);
    showApprovingOffices(data.approvalOffice, data.approver);

    const items = document.getElementById('requisition-items');
    if (!items) return;
    const add = document.getElementById('add-requisition-item');
    const total = document.getElementById('requisition-total');
    const money = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR' });
    function updateTotal() {
        let sum = 0;
        [...items.rows].forEach((row, index) => {
            row.querySelector('.serial').textContent = index + 1;
            const line = Math.round(Number(row.querySelector('.qty').value) * Number(row.querySelector('.rate').value) * 100) / 100;
            row.querySelector('.line-total').textContent = money.format(line || 0);
            sum += line || 0;
            row.querySelector('button').disabled = items.rows.length === 1;
        });
        total.textContent = money.format(sum);
        add.disabled = items.rows.length >= 50;
    }

    function addRow([product = '', quantity = '', rate = ''] = []) {
        const row = items.insertRow();
        row.innerHTML = '<td class="serial"></td><td><select name="product_id[]" aria-label="Product" required></select></td>'
            + '<td><input class="qty" name="quantity[]" aria-label="Quantity" type="number" min="1" step="1" required></td>'
            + '<td><input class="rate" name="estimated_amount[]" aria-label="Unit estimate" type="number" min="0" step="0.01" required></td>'
            + '<td class="line-total"></td><td><button type="button" class="requisition-remove" aria-label="Remove product">×</button></td>';
        const select = row.querySelector('select');
        select.replaceChildren(new Option('Select product', ''), ...data.products.map((item) => new Option(item.label, item.id)));
        select.value = product;
        row.querySelector('.qty').value = quantity;
        row.querySelector('.rate').value = rate;
        row.addEventListener('input', updateTotal);
        row.querySelector('button').addEventListener('click', () => {
            row.remove();
            updateTotal();
        });
        updateTotal();
    }
    add.addEventListener('click', () => addRow());
    (data.items.length ? data.items : [[]]).forEach(addRow);
})();
