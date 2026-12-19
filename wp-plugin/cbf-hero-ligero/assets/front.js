(function(){
"use strict";
function hydrate(s){
	s.querySelectorAll("[data-srcset],[data-src]").forEach(function(e){
		if(e.dataset.srcset){e.setAttribute("srcset",e.dataset.srcset);e.removeAttribute("data-srcset");}
		if(e.dataset.src){e.setAttribute("src",e.dataset.src);e.removeAttribute("data-src");}
	});
	var i=s.querySelector("img");
	return i&&i.decode?i.decode().catch(function(){}):Promise.resolve();
}
function init(el){
	if(el.cbfh){return;}
	el.cbfh=1;
	var c={};try{c=JSON.parse(el.getAttribute("data-cbfh"))||{};}catch(e){}
	var S=[].slice.call(el.querySelectorAll(".cbfh-s")),D=[].slice.call(el.querySelectorAll(".cbfh-dot"));
	var n=S.length,cur=0,busy=false,timer=0,hover=false,seen=true,sp=c.s||900,iv=c.i||6000;
	var still=window.matchMedia&&matchMedia("(prefers-reduced-motion: reduce)").matches;
	if(n<2){return;}
	function go(to,dir){
		if(busy||to===cur){return;}
		to=(to+n)%n;busy=true;clearTimeout(timer);
		var a=S[cur],b=S[to];
		var guard=setTimeout(run,2500);
		hydrate(b).then(function(){clearTimeout(guard);run();});
		function run(){
			if(!busy||b.classList.contains("is-on")){return;}
			el.setAttribute("data-dir",dir||"next");
			void b.offsetWidth;
			a.classList.remove("is-on");a.classList.add("is-prev");a.setAttribute("aria-hidden","true");
			b.classList.add("is-on");b.removeAttribute("aria-hidden");
			a.querySelectorAll("a").forEach(function(x){x.setAttribute("tabindex","-1");});
			b.querySelectorAll("a").forEach(function(x){x.removeAttribute("tabindex");});
			D.forEach(function(d,k){d.classList.toggle("is-on",k===to);});
			cur=to;
			setTimeout(function(){a.classList.remove("is-prev");busy=false;hydrate(S[(cur+1)%n]);plan();},sp+40);
		}
	}
	function plan(){
		clearTimeout(timer);
		if(c.a&&!still&&!(c.p&&hover)&&seen&&!document.hidden){timer=setTimeout(function(){go(cur+1,"next");},iv);}
	}
	if(c.p){
		el.addEventListener("mouseenter",function(){hover=true;clearTimeout(timer);});
		el.addEventListener("mouseleave",function(){hover=false;plan();});
	}
	document.addEventListener("visibilitychange",plan);
	if("IntersectionObserver" in window){
		new IntersectionObserver(function(es){seen=es[0].isIntersecting;plan();}).observe(el);
	}
	D.forEach(function(d,k){d.addEventListener("click",function(){go(k,k<cur?"prev":"next");});});
	var x0=null,y0=0,moved=false;
	el.addEventListener("pointerdown",function(e){x0=e.clientX;y0=e.clientY;moved=false;},{passive:true});
	el.addEventListener("pointerup",function(e){
		if(x0===null){return;}
		var dx=e.clientX-x0,dy=e.clientY-y0;x0=null;
		if(Math.abs(dx)>40&&Math.abs(dx)>Math.abs(dy)){moved=true;go(cur+(dx<0?1:-1),dx<0?"next":"prev");}
	});
	el.addEventListener("pointercancel",function(){x0=null;});
	el.addEventListener("click",function(e){if(moved){e.preventDefault();e.stopPropagation();moved=false;}},true);
	el.addEventListener("dragstart",function(e){e.preventDefault();});
	var start=function(){setTimeout(function(){hydrate(S[1]);plan();},300);};
	if(document.readyState==="complete"){start();}else{window.addEventListener("load",start);}
}
function all(){document.querySelectorAll(".cbfh[data-cbfh]").forEach(init);}
if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",all);}else{all();}
})();
