// ==========================================
// FECHA ACTUAL
// ==========================================

const currentDate = document.getElementById("currentDate");

if (currentDate) {
    currentDate.textContent = new Date().toLocaleDateString("es-PE", {
        day: "numeric",
        month: "long",
        year: "numeric"
    });
}

// ==========================================
// MENU RESPONSIVE
// ==========================================

const menuToggle = document.getElementById("menuToggle");
const sidebar = document.getElementById("sidebar");

if (menuToggle && sidebar) {
    menuToggle.addEventListener("click", () => {
        sidebar.classList.toggle("open");
    });
}

// ==========================================
// ASISTENTE DE REPORTES
// ==========================================

const aiQuestion = document.getElementById("aiQuestion");
const aiMessage = document.getElementById("aiMessage");
const aiForm = document.getElementById("aiForm");
const aiSuggestions = document.getElementById("aiSuggestions");
const aiClear = document.getElementById("aiClear");
const aiSubmit = document.getElementById("aiSubmit");

// ==========================================
// ESCAPAR HTML
// ==========================================

function escapeHTML(text) {
    return String(text).replace(/[&<>"']/g, character => ({
        "&": "&amp;",
        "<": "&lt;",
        ">": "&gt;",
        '"': "&quot;",
        "'": "&#039;"
    })[character]);
}

// ==========================================
// MOSTRAR Y OCULTAR RESULTADOS
// ==========================================

function mostrarMensaje(contenido) {
    if (!aiMessage) return;

    aiMessage.innerHTML = contenido;
    aiMessage.style.display = "block";
}

function limpiarMensaje() {
    if (!aiMessage) return;

    aiMessage.innerHTML = "";
    aiMessage.style.display = "none";
}

// ==========================================
// PREGUNTAS SUGERIDAS
// Solo seleccionan, no consultan.
// ==========================================

if (aiSuggestions && aiQuestion) {

    document.querySelectorAll(".suggestion").forEach(button => {

        button.addEventListener("click", () => {

            aiQuestion.value = button.dataset.question || "";
            aiQuestion.focus();

            // Ocultar sugerencias al seleccionar
            aiSuggestions.style.display = "none";

            // No mostrar respuesta todavía
            limpiarMensaje();

        });

    });

}

// ==========================================
// BOTÓN VACIAR
// ==========================================

if (aiClear) {

    aiClear.addEventListener("click", () => {

        aiQuestion.value = "";

        limpiarMensaje();

        // Volver a mostrar preguntas sugeridas
        if (aiSuggestions) {
            aiSuggestions.style.display = "block";
        }

        aiQuestion.focus();

    });

}

// ==========================================
// CONSULTAR BASE DE DATOS
// ==========================================

if (aiForm && aiQuestion && aiMessage) {

    aiForm.addEventListener("submit", async (event) => {

        event.preventDefault();

        const pregunta = aiQuestion.value.trim();

        if (!pregunta) {

            mostrarMensaje(
                "Escribe una pregunta para continuar."
            );

            aiQuestion.focus();
            return;
        }

        // Ocultar sugerencias al consultar
        if (aiSuggestions) {
            aiSuggestions.style.display = "none";
        }

        mostrarMensaje(
            "Consultando los registros de asistencia..."
        );

        if (aiSubmit) {
            aiSubmit.disabled = true;
            aiSubmit.textContent = "Consultando...";
        }

        try {

            const response = await fetch("api/consultar_asistencia.php", {
                method: "POST",
                headers: {
                    "Content-Type": "application/json"
                },
                body: JSON.stringify({
                    pregunta: pregunta
                })
            });

            if (!response.ok) {
                throw new Error(
                    "No se pudo conectar con el servidor."
                );
            }

            const data = await response.json();

            if (!data.success) {
                throw new Error(
                    data.respuesta || "No se pudo realizar la consulta."
                );
            }

            // Mostrar respuesta obtenida de la base de datos
            mostrarMensaje(`
                <strong>Resultado del asistente</strong>

                <br><br>

                <strong>Pregunta:</strong>

                <p>${escapeHTML(pregunta)}</p>

                <br>

                <strong>Respuesta:</strong>

                <pre class="respuesta-asistente">${escapeHTML(data.respuesta)}</pre>
            `);

        } catch (error) {

            mostrarMensaje(`
                <strong>Error en la consulta</strong>

                <br><br>

                ${escapeHTML(error.message)}
            `);

        } finally {

            if (aiSubmit) {
                aiSubmit.disabled = false;
                aiSubmit.textContent = "Consultar";
            }

        }

    });

}