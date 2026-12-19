/* Slider ligero: slide repeater in the editor. Plain DOM, kept in sync with a hidden JSON field. */
(function ($) {
	"use strict";
	var $json = $("#cbfh-slides-json"), $list = $("#cbfh-list");
	if (!$json.length) { return; }
	var slides = JSON.parse($json.val() || "[]");
	var thumbs = JSON.parse($("#cbfh-thumbs").val() || "{}");
	var blank = JSON.parse($("#cbfh-default-slide").val() || "{}");

	function esc(v) { return $("<div>").text(v == null ? "" : String(v)).html(); }
	function sync() { $json.val(JSON.stringify(slides)); }

	function imgField(i, key, label, hint) {
		var id = slides[i][key], url = id ? thumbs[id] : "";
		return '<div class="cbfh-img" data-key="' + key + '">' +
			'<span class="cbfh-lab">' + label + '</span>' +
			'<div class="cbfh-prev">' + (url ? '<img src="' + esc(url) + '" alt="">' : '<em>' + esc(hint) + '</em>') + '</div>' +
			'<button type="button" class="button cbfh-pick">Elegir</button> ' +
			(id ? '<button type="button" class="button-link cbfh-clear">Quitar</button>' : '') +
			'</div>';
	}
	function text(i, key, label, ph, area) {
		var v = esc(slides[i][key]);
		return '<label class="cbfh-f"><span>' + label + '</span>' +
			(area ? '<textarea data-key="' + key + '" rows="2" placeholder="' + esc(ph) + '">' + v + '</textarea>'
				: '<input type="text" data-key="' + key + '" value="' + v + '" placeholder="' + esc(ph) + '">') + '</label>';
	}
	function select(i, key, label, opts) {
		var h = '<label class="cbfh-f"><span>' + label + '</span><select data-key="' + key + '">';
		$.each(opts, function (k, l) { h += '<option value="' + k + '"' + (slides[i][key] === k ? " selected" : "") + ">" + l + "</option>"; });
		return h + "</select></label>";
	}

	function card(i) {
		var s = slides[i];
		return '<div class="cbfh-card" data-i="' + i + '">' +
			'<div class="cbfh-head"><strong>Slide ' + (i + 1) + '</strong>' +
			'<span><button type="button" class="button-link cbfh-up" title="Subir">↑</button> ' +
			'<button type="button" class="button-link cbfh-down" title="Bajar">↓</button> ' +
			'<button type="button" class="button-link cbfh-dup">Duplicar</button> ' +
			'<button type="button" class="button-link cbfh-del">Eliminar</button></span></div>' +
			'<div class="cbfh-imgs">' +
			imgField(i, "img_d", "Computador", "Obligatoria") +
			imgField(i, "img_t", "Tablet (opcional)", "Usa la de computador") +
			imgField(i, "img_m", "Celular (opcional)", "Usa la de tablet o computador") +
			imgField(i, "img_badge", "Logos bajo el botón (opcional)", "Ninguno") +
			"</div>" +
			'<div class="cbfh-grid">' +
			text(i, "kicker", "Etiqueta", "PRECIOS EN PREVENTA") +
			text(i, "title", "Título", "Es el momento para registrarte", true) +
			text(i, "text", "Texto", "Opcional", true) +
			text(i, "btn_text", "Texto del botón", "INSCRIPCIONES ABIERTAS") +
			text(i, "btn_url", "Enlace del botón", "https://") +
			text(i, "link", "Enlace de todo el slide (opcional)", "https://") +
			text(i, "alt", "Descripción de la imagen (SEO)", "Tangara multicolor, ave de Colombia") +
			select(i, "pos", "Posición del texto", { left: "Izquierda", center: "Centro", right: "Derecha" }) +
			select(i, "vpos", "Altura del texto", { top: "Arriba", middle: "Centro", bottom: "Abajo" }) +
			select(i, "tsize", "Tamaño del título", { s: "Pequeño", m: "Normal", l: "Grande" }) +
			select(i, "theme", "Color del texto", { dark: "Oscuro (fondo claro)", light: "Blanco (fondo oscuro)" }) +
			'<label class="cbfh-f cbfh-chk"><input type="checkbox" data-key="hide_text_d"' + (s.hide_text_d ? " checked" : "") + '> La imagen de computador y tablet ya trae el texto (no mostrar textos ahí)</label>' +
			select(i, "m_pos", "Posición del texto en celular", { "": "Igual que en computador", left: "Izquierda", center: "Centro", right: "Derecha" }) +
			select(i, "m_vpos", "Altura del texto en celular", { "": "Igual que en computador", top: "Arriba", middle: "Centro", bottom: "Abajo" }) +
			select(i, "m_mode", "Textos en celular", { same: "Los mismos", custom: "Distintos para celular", none: "Sin textos (la imagen ya los trae)" }) +
			"</div>" +
			'<div class="cbfh-grid cbfh-mob"' + (s.m_mode === "custom" ? "" : ' hidden') + ">" +
			text(i, "m_kicker", "Etiqueta en celular", "") +
			text(i, "m_title", "Título en celular", "", true) +
			text(i, "m_text", "Texto en celular", "", true) +
			text(i, "m_btn_text", "Botón en celular", "") +
			"</div></div>";
	}

	function draw() {
		var h = "";
		for (var i = 0; i < slides.length; i++) { h += card(i); }
		$list.html(h || "<p><em>Aún no hay slides.</em></p>");
		sync();
	}

	$list.on("input change", "[data-key]", function () {
		var i = $(this).closest(".cbfh-card").data("i"), k = $(this).data("key");
		if (/^img_/.test(k)) { return; }
		slides[i][k] = this.type === "checkbox" ? this.checked : $(this).val();
		if (k === "m_mode") { $(this).closest(".cbfh-card").find(".cbfh-mob").prop("hidden", slides[i][k] !== "custom"); }
		sync();
	});
	$list.on("click", ".cbfh-pick", function () {
		var $f = $(this).closest(".cbfh-img"), i = $(this).closest(".cbfh-card").data("i"), key = $f.data("key");
		var frame = wp.media({ title: "Elegir imagen", library: { type: "image" }, multiple: false, button: { text: "Usar imagen" } });
		frame.on("select", function () {
			var a = frame.state().get("selection").first().toJSON();
			slides[i][key] = a.id;
			thumbs[a.id] = (a.sizes && a.sizes.medium ? a.sizes.medium.url : a.url);
			if (key === "img_d" && !slides[i].alt && a.alt) { slides[i].alt = a.alt; }
			draw();
		});
		frame.open();
	});
	$list.on("click", ".cbfh-clear", function () {
		var i = $(this).closest(".cbfh-card").data("i");
		slides[i][$(this).closest(".cbfh-img").data("key")] = 0;
		draw();
	});
	$list.on("click", ".cbfh-del", function () {
		if (!window.confirm("¿Eliminar este slide?")) { return; }
		slides.splice($(this).closest(".cbfh-card").data("i"), 1);
		draw();
	});
	$list.on("click", ".cbfh-dup", function () {
		var i = $(this).closest(".cbfh-card").data("i");
		slides.splice(i + 1, 0, $.extend({}, slides[i]));
		draw();
	});
	$list.on("click", ".cbfh-up, .cbfh-down", function () {
		var i = $(this).closest(".cbfh-card").data("i"), j = $(this).hasClass("cbfh-up") ? i - 1 : i + 1;
		if (j < 0 || j >= slides.length) { return; }
		var t = slides[i]; slides[i] = slides[j]; slides[j] = t;
		draw();
	});
	$("#cbfh-add").on("click", function () { slides.push($.extend({}, blank)); draw(); });
	$("#post").on("submit", sync);
	draw();
})(jQuery);
