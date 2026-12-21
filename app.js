const toggle = document.querySelector(".menu-toggle");
const navigation = document.querySelector("#navigation");

if (toggle && navigation) {

    toggle.addEventListener("click", function () {

        const opened = navigation.classList.toggle("open");

        toggle.setAttribute(
            "aria-expanded",
            String(opened)
        );
    });

    document.addEventListener("keydown", function (event) {

        if (event.key === "Escape") {

            navigation.classList.remove("open");

            toggle.setAttribute("aria-expanded", "false");
        }
    });

    const currentPage =
        new URLSearchParams(window.location.search)
            .get("page") || "dashboard";

    navigation.querySelectorAll("a").forEach(function (link) {

        const linkPage =
            new URL(link.href).searchParams.get("page");

        if (linkPage === currentPage) {

            link.classList.add("active");

            link.setAttribute("aria-current", "page");
        }
    });
}

function addSlot() {

    const slots = document.getElementById("slots");

    if (!slots || slots.children.length >= 20) {
        return;
    }

    const row = slots.firstElementChild.cloneNode(true);

    row.querySelectorAll("input, select").forEach(function (field) {

        field.value = "";
    });

    const removeButton = document.createElement("button");

    removeButton.type = "button";

    removeButton.textContent = "Remove Facility";

    removeButton.addEventListener("click", function () {

        row.remove();

        calculateFee();
    });

    row.appendChild(removeButton);

    slots.appendChild(row);

    calculateFee();
}

function toMinutes(time) {

    const parts = time.split(":").map(Number);

    return parts[0] * 60 + parts[1];
}

function calculateFee() {

    let total = 0;

    document.querySelectorAll(".slot").forEach(function (slot) {

        const court = slot.querySelector(
            'select[name="court_id[]"]'
        );

        const start = slot.querySelector(
            'input[name="start_time[]"]'
        ).value;

        const end = slot.querySelector(
            'input[name="end_time[]"]'
        ).value;

        if (!court.value || !start || !end) {
            return;
        }

        const option = court.options[court.selectedIndex];

        const rate = Number(option.dataset.rate || 0);

        const duration = toMinutes(end) - toMinutes(start);

        if (duration > 0) {

            total += Math.round(
                duration / 60 * rate * 100
            ) / 100;
        }
    });

    const display = document.getElementById("totalFee");

    if (display) {

        display.textContent = total.toFixed(2);
    }
}

const slots = document.getElementById("slots");

if (slots) {

    slots.addEventListener("change", calculateFee);

    slots.addEventListener("input", calculateFee);
}