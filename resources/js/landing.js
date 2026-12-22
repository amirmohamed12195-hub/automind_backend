/* Uses three.js (MIT). The notice is served at /licenses/three.txt because the build strips comments. */
/* AutoMind landing page: one fixed WebGL scene choreographed by the scroll position. */
import * as T from 'three';
import {MarchingCubes} from 'three/addons/objects/MarchingCubes.js';
import {plug} from './landing/plug.js';

const $=s=>document.querySelector(s), $$=s=>[...document.querySelectorAll(s)];
const {clamp,lerp,smoothstep:ss}=T.MathUtils, rad=Math.PI/180;
const still=matchMedia('(prefers-reduced-motion:reduce)').matches;
const touch=matchMedia('(pointer:coarse)').matches;
const sections=$$('main section'), bar=$('#bar'), steps=$$('#steps li'), cards=$$('.card');
const LIGHT=[2,4]; // sections with dark text

const canvas=$('#gl'), art=JSON.parse(canvas.dataset.scene); // image URLs, part names and report card boxes from the Blade view
const side=document.documentElement.dir==='rtl'?1:-1; // the poses are written for Arabic; English mirrors them

/* ---------- renderer, camera, studio light ---------- */
let renderer;
try{renderer=new T.WebGLRenderer({canvas,antialias:true,powerPreference:'high-performance'})}
catch(e){document.documentElement.classList.add('flat');throw e}
renderer.toneMapping=T.NeutralToneMapping;
renderer.transmissionResolutionScale=touch?.5:.8;
const scene=new T.Scene(), camera=new T.PerspectiveCamera(27,1,1,400);
camera.position.z=100;
const H=2*100*Math.tan(27*rad/2); let W=H, tall=false, vh=innerHeight, ratio=Math.min(devicePixelRatio,touch?1.6:2);

{ // softboxes painted into an equirect environment, same rig as the spark plug study
  const w=512,h=256,data=new Uint16Array(w*h*4),dir=new T.Vector3();
  const lights=[[-1,.32,.66,.23,.87,5.7,[.79,.91,1]],[.75,.2,-1,.14,1.25,7.5,[1,.91,.78]],[.9,-.6,.45,.12,.72,5,[1,.94,.84]],
   [-.35,.85,-.6,.78,.19,4,[.62,.78,1]],[.1,.45,1,.53,.095,3,[1,.96,.87]],[-.78,-.64,-.85,.65,.11,3.8,[.87,.92,1]],
   [0,1,.14,.94,.28,3.5,[1,1,1]],[.17,-1,-.15,.58,.12,2,[.2,.6,1]]].map(([x,y,z,a,b,i,c])=>{
    const d=new T.Vector3(x,y,z).normalize(),r=new T.Vector3(-z,0,x).normalize();return{d,r,u:new T.Vector3().crossVectors(d,r),a,b,i,c}});
  for(let y=0;y<h;y++)for(let x=0;x<w;x++){
    const t=((x+.5)/w-.5)*Math.PI*2,p=((y+.5)/h-.5)*Math.PI;dir.set(Math.cos(t)*Math.cos(p),Math.sin(p),Math.sin(t)*Math.cos(p));
    const b=.05+.05*Math.max(0,dir.y),v=[b*.6,b*1.1,b*2.1];
    for(const l of lights){const d=l.d.dot(dir);if(d<=0)continue;
      const a=Math.abs(dir.dot(l.r)/d)/l.a,q=dir.dot(l.u)/d/l.b,r=Math.max(a,Math.abs(q));if(r>1.03)continue;
      const f=(1-ss(r,.94,1.03))*(.78+.22*q)*l.i;for(let k=0;k<3;k++)v[k]+=f*l.c[k]}
    for(let k=0;k<4;k++)data[4*(x+w*y)+k]=T.DataUtils.toHalfFloat(k===3?1:v[k])}
  const env=new T.DataTexture(data,w,h,T.RGBAFormat,T.HalfFloatType);env.mapping=T.EquirectangularReflectionMapping;env.needsUpdate=true;
  scene.environment=env;scene.environmentIntensity=.95;
}

/* ---------- backdrop: each section's colour rises like a wave ---------- */
const load=f=>{const t=new T.TextureLoader().load(f);t.colorSpace=T.SRGBColorSpace;t.anisotropy=8;return t};
const bands=[ // base, glow, glow x, glow y
 ['#0a63e4','#21b4ff',.26,.55],['#010511','#0a2f8a',.33,.42],['#14c3e2','#a5f3ff',.5,.36],['#041233','#0a5ce0',.5,.42],
 ['#dcecfc','#ffffff',.3,.55],['#020a1f','#0b46b4',.75,.3],['#075fdd','#1fb0ff',.5,.42]].map(([a,b,x,y])=>({a:new T.Color(a),b:new T.Color(b),p:new T.Vector2(side>0?x:1-x,y)}));
const word=load(art.wordmark);word.colorSpace=T.NoColorSpace;
const U={a0:{value:new T.Color()},b0:{value:new T.Color()},p0:{value:new T.Vector2()},a1:{value:new T.Color()},b1:{value:new T.Color()},p1:{value:new T.Vector2()},
 f:{value:0},t:{value:0},asp:{value:1},word:{value:word},wordY:{value:-9}};
const back=new T.Mesh(new T.PlaneGeometry(2,2),new T.ShaderMaterial({uniforms:U,depthWrite:false,depthTest:false,toneMapped:false,
 vertexShader:'varying vec2 v;void main(){v=uv;gl_Position=vec4(position.xy,.999,1.);}',
 fragmentShader:`varying vec2 v;uniform vec3 a0,b0,a1,b1;uniform vec2 p0,p1;uniform float f,t,asp,wordY;uniform sampler2D word;
 vec3 field(vec3 a,vec3 b,vec2 p){vec2 d=(v-p)*vec2(asp,1.);float g=exp(-dot(d,d)*3.2/max(asp,.7));return mix(a,b,g);}
 void main(){
  float amp=.05*sin(3.14159*f);
  float e=f+amp*(sin(v.x*5.+t*.9)+.55*sin(v.x*11.-t*1.3)+.25*sin(v.x*19.+t*1.7));
  if(f<=0.)e=-1.;if(f>=1.)e=2.;
  float m=smoothstep(-.0012,.0012,e-v.y);
  vec3 c=mix(field(a0,b0,p0),field(a1,b1,p1),m);
  float d=e-v.y; c+=vec3(.35,.75,1.)*(m*exp(-max(d,0.)*70.)*.55+(1.-m)*exp(min(d,0.)*26.)*.12)*step(0.,e)*step(e,1.2);
  float ww=min(.94,1.75/asp),wh=ww*asp*.111; vec2 q=vec2((v.x-.5)/ww+.5,(v.y-wordY)/wh+.5);
  if(q.x>0.&&q.x<1.&&q.y>0.&&q.y<1.)c=mix(c,vec3(.92,.97,1.),texture2D(word,q).r*.96);
  c+=(fract(sin(dot(gl_FragCoord.xy,vec2(12.98,78.23)))*43758.5)-.5)/300.;
  gl_FragColor=vec4(c,1.);
  #include <colorspace_fragment>
 }`}));
back.frustumCulled=false;back.renderOrder=-10;scene.add(back);

/* ---------- the spark plug ---------- */
const part=plug(touch), rail=new T.Group(), tilt=new T.Group(), rock=new T.Group();
rail.add(tilt);tilt.add(rock);rock.add(part);scene.add(rail);
const lift={ground:-20,core:-8,shell:0,seal:7,hex:17,ins:31,term:46};
const piece=n=>/ground|Ground|Contact pad/.test(n)?'ground':/nose|Centre post|Fine wire/.test(n)?'core':/cavity|Firing end|thread|Thread/.test(n)?'shell':
 /washer|Seat shadow|Sealing lip/.test(n)?'seal':/porcelain/.test(n)?'ins':/Terminal/.test(n)?'term':'hex';
const pieces=part.children.map(o=>{o.material.side=T.DoubleSide;return{o,y:o.position.y,d:lift[piece(o.name)]}});
const rod=new T.Mesh(new T.CylinderGeometry(.95,.95,1,32),new T.MeshPhysicalMaterial({color:0xc9a27a,metalness:1,roughness:.25}));part.add(rod);

/* spark across the electrode gap */
const gap=new T.Group();gap.position.y=-28.5;part.add(gap);
const hot=new T.MeshBasicMaterial({color:0xffffff,transparent:true,toneMapped:false}), arcs=[0,1,2].map(()=>{const m=new T.Mesh(new T.BufferGeometry(),hot);gap.add(m);return m});
const glowTex=(()=>{const c=document.createElement('canvas');c.width=c.height=256;const g=c.getContext('2d'),r=g.createRadialGradient(128,128,0,128,128,128);
 r.addColorStop(0,'#fff');r.addColorStop(.08,'rgba(190,240,255,.85)');r.addColorStop(.3,'rgba(40,150,255,.28)');r.addColorStop(1,'rgba(0,60,255,0)');g.fillStyle=r;g.fillRect(0,0,256,256);return new T.CanvasTexture(c)})();
const glow=new T.Sprite(new T.SpriteMaterial({map:glowTex,blending:T.AdditiveBlending,depthWrite:false,transparent:true,toneMapped:false}));gap.add(glow);
const flash=new T.PointLight(0x4db8ff,0,0,1.2);flash.position.z=1.6;gap.add(flash);
let arcAt=0;
function strike(t){if(t-arcAt<.09)return;arcAt=t;
 arcs.forEach((m,i)=>{const pts=[],bow=(Math.random()-.5)*.5,bz=(Math.random()-.5)*.5;
  for(let j=0;j<=9;j++){const u=j/9,k=Math.sin(u*Math.PI);pts.push(new T.Vector3(k*bow+(Math.random()-.5)*.13*k,.42-u*.86,k*bz+(Math.random()-.5)*.13*k))}
  m.geometry.dispose();m.geometry=new T.TubeGeometry(new T.CatmullRomCurve3(pts,false,'catmullrom',.1),40,i?.009:.022,6)})}

/* ---------- liquid glass drops ---------- */
const glass=new T.MeshPhysicalMaterial({color:0xffffff,transmission:1,roughness:.02,ior:1.32,thickness:.3,metalness:0,dispersion:touch?0:2.5,
 specularIntensity:1,envMapIntensity:1.15,attenuationColor:new T.Color('#c4efff'),attenuationDistance:60});
const drops=new MarchingCubes(touch?54:72,glass,false,false,touch?30000:50000);drops.isolation=80;drops.frustumCulled=false;scene.add(drops);
const seeds=[[.0,1,.20,1.5],[2.1,-.7,.27,.75],[4.0,.8,.24,1.05],[5.2,-1.1,.17,.6],[1.2,.55,.31,.34],[3.1,-.5,.32,.45],[.6,.9,.12,.9]];
function pour(t,size){drops.reset();
 seeds.forEach(([a,w,r,s],i)=>{const q=a+t*w*.32,z=.5+Math.sin(q*1.3+i)*.12;
  drops.addBall(.5+Math.cos(q)*r,.5+Math.sin(q*1.13+a)*r*.95,z,s*size,12)});drops.update()}

/* ---------- phone with the real screens ---------- */
const phone=new T.Group();scene.add(phone);
const PW=9.23,PH=20;
const rr=(w,h,r)=>{const s=new T.Shape(),x=-w/2,y=-h/2;s.moveTo(x+r,y);s.lineTo(x+w-r,y);s.absarc(x+w-r,y+r,r,-Math.PI/2,0);s.lineTo(x+w,y+h-r);s.absarc(x+w-r,y+h-r,r,0,Math.PI/2);
 s.lineTo(x+r,y+h);s.absarc(x+r,y+h-r,r,Math.PI/2,Math.PI);s.lineTo(x,y+r);s.absarc(x+r,y+r,r,Math.PI,Math.PI*1.5);return s};
const face=(w,h,r,u0=0,v0=0,u1=1,v1=1)=>{const g=new T.ShapeGeometry(rr(w,h,r),20),p=g.attributes.position,uv=g.attributes.uv;
 for(let i=0;i<p.count;i++)uv.setXY(i,lerp(u0,u1,p.getX(i)/w+.5),lerp(v0,v1,p.getY(i)/h+.5));return g};
{const body=new T.ExtrudeGeometry(rr(PW+.62,PH+.62,1.75),{depth:.62,bevelEnabled:true,bevelSize:.16,bevelThickness:.16,bevelSegments:6,curveSegments:24});body.translate(0,0,-.31);
 phone.add(new T.Mesh(body,new T.MeshPhysicalMaterial({color:0x6d8fc0,metalness:1,roughness:.24,clearcoat:.5})));
 const rim=new T.Mesh(face(PW+.5,PH+.5,1.7),new T.MeshBasicMaterial({color:0x01040b}));rim.position.z=.475;phone.add(rim);
 for(const [x,y,l] of [[1,3.4,2.6],[-1,4.6,1.4],[-1,2.4,1.4]]){const b=new T.Mesh(new T.BoxGeometry(.2,l,.3),phone.children[0].material);b.position.set(x*(PW/2+.5),y,0);phone.add(b)}}
const shots=art.screens.map(load);
const screenU={a:{value:shots[0]},b:{value:shots[1]},m:{value:0}};
const screen=new T.Mesh(face(PW,PH,1.45),new T.ShaderMaterial({uniforms:screenU,toneMapped:false,
 vertexShader:'varying vec2 v;void main(){v=uv;gl_Position=projectionMatrix*modelViewMatrix*vec4(position,1.);}',
 fragmentShader:`varying vec2 v;uniform sampler2D a,b;uniform float m;void main(){
  float e=m*1.16-.08+.022*sin(v.x*7.+m*9.)*sin(3.1416*m),k=smoothstep(-.012,.012,e-v.y);
  vec3 c=mix(texture2D(a,v+vec2(0.,-.05*m)).rgb,texture2D(b,v+vec2(0.,.12*(1.-m)*(1.-m))).rgb,k);
  c+=vec3(.1,.6,1.)*exp(-abs(e-v.y)*60.)*sin(3.1416*m);gl_FragColor=vec4(c,1.);
  #include <colorspace_fragment>
 }`}));screen.position.z=.5;phone.add(screen);
const isle=new T.Mesh(face(2.5,.68,.33),new T.MeshBasicMaterial({color:0}));isle.position.set(0,PH/2-.72,.51);phone.add(isle);
// report cards that lift off the screen; pixel boxes in the 1290x2796 capture
const popMat=new T.MeshBasicMaterial({map:shots[2],toneMapped:false}), pops=art.cards.map(([x0,y0,x1,y1])=>{
 const w=(x1-x0)/1290*PW,h=(y1-y0)/2796*PH,m=new T.Mesh(face(w,h,.4,x0/1290,1-y1/2796,x1/1290,1-y0/2796),popMat);
 m.position.set(((x0+x1)/2/1290-.5)*PW,(.5-(y0+y1)/2/2796)*PH,.52);
 phone.add(m);return m});
const shade=new T.Mesh(new T.PlaneGeometry(1,1),new T.ShaderMaterial({transparent:true,depthWrite:false,toneMapped:false,
 vertexShader:'varying vec2 v;void main(){v=uv-.5;gl_Position=projectionMatrix*modelViewMatrix*vec4(position,1.);}',
 fragmentShader:'varying vec2 v;void main(){float d=1.-smoothstep(0.,.5,length(v));gl_FragColor=vec4(.0,.1,.32,d*d*.55);}'}));
shade.scale.set(20,30,1);shade.position.set(1.2,-2.2,-5);phone.add(shade);

/* ---------- choreography: one pose per section ----------
   x,y: fractions of the half screen. s: world scale. rz,rx: degrees. spin: radians. at: point on the plug held at x,y */
let poses=[];
function layout(){
 const w=document.documentElement.clientWidth;vh=innerHeight;W=H*w/vh;tall=w<=820;
 renderer.setPixelRatio(ratio);renderer.setSize(w,vh,false);camera.aspect=w/vh;camera.updateProjectionMatrix();U.asp.value=w/vh;
 const full=H/83, fit=Math.min(.84*W/152,.5*H/60);
 poses=tall?[
  {x:.02,y:-.5,s:full*.78,rz:-52,rx:-22,spin:2.2,at:9, bx:.1,by:-.5,bs:1,bz:W*.95},
  {x:.05,y:.2,s:W/7.4,rz:12,rx:-12,spin:3.3,at:-28.4, bx:-1.6,by:-1.6,bs:.2,bz:W*.9},
  {x:0,y:-.27,s:.66*H/152,rz:0,rx:-12,spin:5.2,at:23, bx:1.9,by:.4,bs:.2,bz:W*.9},
  {x:0,y:-.02,s:full*.4,rz:-24,rx:-16,spin:8.6,at:10, bx:0,by:0,bs:.7,bz:W*.95},
  {x:-2.6,y:.5,s:full*.5,rz:-60,rx:-16,spin:10,at:10, bx:.25,by:-.35,bs:.85,bz:W*1.05},
  {x:-2.4,y:-.6,s:full*.5,rz:-70,rx:-16,spin:11,at:10, bx:-.2,by:.8,bs:1,bz:W*1.05},
  {x:0,y:-.12,s:full*.62,rz:-50,rx:-20,spin:13.6,at:10, bx:0,by:-.12,bs:1,bz:W*1.0}]:[
  {x:-.46,y:-.03,s:full*1.16,rz:-30,rx:-24,spin:2.2,at:9, bx:-.44,by:-.04,bs:1.15,bz:H*.62},
  {x:-.36,y:.02,s:H/7.2,rz:12,rx:-12,spin:3.3,at:-28.4, bx:-1.9,by:-1,bs:.25,bz:H*.6},
  {x:0,y:-.24,s:fit,rz:-86,rx:-14,spin:5.2,at:23, bx:1.7,by:.9,bs:.3,bz:H*.6},
  {x:0,y:-.24,s:full*.74,rz:-14,rx:-16,spin:8.6,at:10, bx:0,by:-.22,bs:.8,bz:H*.5},
  {x:-2.2,y:.3,s:full*.8,rz:-60,rx:-16,spin:10,at:10, bx:-.46,by:-.02,bs:1.25,bz:H*.8},
  {x:-2,y:-.4,s:full*.8,rz:-70,rx:-16,spin:11,at:10, bx:-.5,by:.45,bs:1.7,bz:H*.72},
  {x:0,y:-.3,s:full*.86,rz:-68,rx:-20,spin:13.6,at:10, bx:0,by:-.24,bs:.85,bz:H*.6}];
 if(side<0)for(const p of poses){p.x*=-1;p.bx*=-1;p.rz*=-1;p.spin=Math.PI-p.spin}
 lens();
}

/* HTML labels that follow the exploded parts */
const tagData=[[48,46],[30,31],[6,17],[-15,0],[-28,-20]].map((d,i)=>[art.parts[i],...d]);
for(const [name] of tagData){const line=document.createElement('i'),tag=document.createElement('span');line.className='lead';tag.className='tag';tag.textContent=name;$('#tags').append(line,tag)}
const tags=$$('.tag'),leads=$$('.lead'),pv=new T.Vector3();
function label(e,show){const w=innerWidth;
 tagData.forEach(([,y,d],i)=>{pv.set(0,y+d*e,0);part.localToWorld(pv);pv.project(camera);
  const x=(pv.x+1)/2*w,py=(1-pv.y)/2*vh,o=show*ss(e,.35+i*.08,.6+i*.08),el=tags[i],r=(i===2?11:8)*rail.scale.x/H*vh;
  let dx=0,dy=0;if(tall)dx=(i%2?1:-1)*(r+24);else dy=(i%2?1:-1)*(r+46);
  const bw=el.offsetWidth,bh=el.offsetHeight;el.style.opacity=leads[i].style.opacity=o;
  const lx=tall?clamp(dx>0?x+dx:x+dx-bw,8,w-bw-8):clamp(x-bw/2,10,w-bw-10),ly=py+dy-(tall?bh/2:dy<0?bh:0);
  el.style.transform=`translate(${lx}px,${ly}px)`;
  const len=tall?24:46;leads[i].style.height=len*o+'px';
  leads[i].style.transform=tall?`translate(${x+Math.sign(dx)*r}px,${py}px) rotate(${dx>0?-90:90}deg)`:`translate(${x}px,${py+Math.sign(dy)*r}px) rotate(${dy>0?0:180}deg)`})}

/* Chromium can bend the backdrop at the rim of a panel; other browsers keep the frosted glass */
const bends=!touch&&!!navigator.userAgentData?.brands?.some(b=>b.brand==='Chromium');
function lens(){if(!bends)return;
 $('#defs').innerHTML=$$('.glass').map((el,n)=>{const w=el.offsetWidth,h=el.offsetHeight,R=Math.min(parseFloat(getComputedStyle(el).borderRadius),h/2),q=2,cw=Math.ceil(w/q),ch=Math.ceil(h/q);
  const c=document.createElement('canvas');c.width=cw;c.height=ch;const g=c.getContext('2d'),im=g.createImageData(cw,ch),rim=Math.min(30,h/2);
  for(let y=0;y<ch;y++)for(let x=0;x<cw;x++){const px=x*q-w/2,py=y*q-h/2,qx=Math.abs(px)-(w/2-R),qy=Math.abs(py)-(h/2-R);
   const d=Math.hypot(Math.max(qx,0),Math.max(qy,0))+Math.min(Math.max(qx,qy),0)-R;let nx=0,ny=0;
   if(qx>0&&qy>0){const l=Math.hypot(qx,qy);nx=qx/l;ny=qy/l}else if(qx>qy)nx=1;else ny=1;
   const k=Math.pow(clamp(1+d/rim,0,1),2.2),i=4*(y*cw+x);
   im.data[i]=128-127*nx*Math.sign(px)*k;im.data[i+1]=128-127*ny*Math.sign(py)*k;im.data[i+2]=0;im.data[i+3]=255}
  g.putImageData(im,0,0);el.style.backdropFilter=`url(#lg${n}) blur(5px) saturate(1.6)`;
  return `<filter id="lg${n}" x="0" y="0" width="${w}" height="${h}" filterUnits="userSpaceOnUse" primitiveUnits="userSpaceOnUse" color-interpolation-filters="sRGB"><feImage href="${c.toDataURL()}" x="0" y="0" width="${w}" height="${h}" preserveAspectRatio="none" result="m"/><feDisplacementMap in="SourceGraphic" in2="m" scale="72" xChannelSelector="R" yChannelSelector="G"/></filter>`}).join('')}

const waves=$$('#wave line');

/* ---------- scroll ---------- */
function where(y){ // section index, 0..1 travel to the next one, 0..1 progress while pinned
 let i;for(i=0;i<sections.length-1&&y>=sections[i+1].offsetTop;i++);
 const s=sections[i],hold=s.offsetHeight-vh,d=y-s.offsetTop;
 return{i,f:i<sections.length-1?clamp((d-hold)/vh,0,1):0,l:clamp(d/Math.max(hold,1),0,1)}}
const mouse={x:0,y:0,tx:0,ty:0};addEventListener('pointermove',e=>{if(e.pointerType==='mouse'){mouse.tx=e.clientX/innerWidth*2-1;mouse.ty=e.clientY/innerHeight*2-1}},{passive:true});
const heads=[[2,$('#parts .copy')],[3,$('#signals .copy')]];
let sy=scrollY,last=0,t=0,born=0,slow=0,frames=0;
const ease=x=>x*x*(3-2*x), mix=(a,b,f,k)=>lerp(a[k],b[k],f);

function frame(now){
 const gapS=Math.min((now-last)/1000||.016,.25),dt=Math.min(gapS,.05);last=now;if(!still)t+=dt;born+=dt;
 sy=still?scrollY:lerp(sy,scrollY,1-Math.exp(-gapS*9));
 mouse.x=lerp(mouse.x,mouse.tx,1-Math.exp(-dt*5));mouse.y=lerp(mouse.y,mouse.ty,1-Math.exp(-dt*5));

 // backdrop follows the real scroll so text always sits on its own colour
 const r=where(scrollY),A=bands[r.i],B=bands[Math.min(r.i+1,6)];
 U.a0.value=A.a;U.b0.value=A.b;U.p0.value=A.p;U.a1.value=B.a;U.b1.value=B.b;U.p1.value=B.p;U.f.value=r.f;U.t.value=t;
 U.wordY.value=(r.i===6?1:r.i===5?r.f:-9)-(tall?.47:.53);
 bar.classList.toggle('dark',LIGHT.includes(r.f>.93?r.i+1:r.i));

 // centred headings wait until the plug has moved out of their way
 heads.forEach(([n,e])=>e.style.opacity=r.i===n-1?ss(r.f,n===3?.84:.68,.97):1);

 const c=where(sy),f=ease(clamp(c.f*1.35,0,1)),a=poses[c.i],b=poses[Math.min(c.i+1,6)],m=k=>mix(a,b,f,k),at=n=>c.i===n?1-c.f:c.i===n-1?c.f:0;
 const intro=still?1:1-Math.pow(1-clamp(born/1.7,0,1),4);

 // plug
 const s=Math.exp(lerp(Math.log(a.s),Math.log(b.s),f));
 const boom=c.i===2?ss(c.l,.02,.5)*(1-ss(c.f,.15,.8)):0;
 rail.visible=Math.abs(m('x'))<1.95;
 rail.position.set(m('x')*W/2-side*(1-intro)*W*.5,m('y')*H/2+Math.sin(t*.8)*.35*(1-at(1)),-(1-intro)*30);rail.scale.setScalar(s);
 rail.rotation.z=m('rz')*rad-side*(1-intro)*1.6;tilt.rotation.x=(m('rx')+mouse.y*5)*rad;
 rock.rotation.y=m('spin')+(1-intro)*5+mouse.x*.18+Math.sin(t*.35)*.12+(c.i===2?c.l*1.1:c.i>2?1.1:0);
 part.position.y=-m('at');
 for(const p of pieces)p.o.position.y=p.y+p.d*boom;
 const lo=lerp(-18,-27,boom),hi=lerp(40,92,boom);rod.scale.y=hi-lo;rod.position.y=(hi+lo)/2;

 // spark
 const fire=ss(at(1),.55,1);gap.visible=fire>.01;
 if(gap.visible){strike(still?0:t);const n=.86+.14*Math.sin(t*7);hot.opacity=fire;glow.material.opacity=fire*n;glow.scale.setScalar(5.6*n);flash.intensity=fire*n*26*s}

 // drops
 const bs=m('bz')*.92;drops.position.set(m('bx')*W/2+mouse.x*1.2,m('by')*H/2-mouse.y*1.2,lerp(10,-28,at(4)));drops.scale.setScalar(bs);
 drops.visible=m('bs')>.32&&Math.abs(m('bx'))<1.5;if(drops.visible)pour(t+scrollY/vh*1.3,m('bs')*(.4+.6*intro)*.62);

 // phone
 const ph=at(4);phone.visible=ph>.001;
 if(phone.visible){const inn=c.i===3?1-f:0,out=c.i===4?f:0,l=c.i===4?c.l:0,q=c.i<4?0:c.l;
  const size=tall?Math.min(.5*H/PH,.78*W/PW):Math.min(.78*H/PH,.4*W/PW),z1=ss(q,.22,.36),z2=ss(q,.56,.7);
  phone.scale.setScalar(size);
  phone.position.set((tall?0:-.44*side)*W/2+(mouse.x*.6),(tall?-.42:-.09)*H/2-inn*H*1.05+out*H*1.1+Math.sin(t*.9)*.25,0);
  phone.rotation.set((8-14*q)*rad+inn*.7+mouse.y*.06,side*((-24+z1*44-z2*34)*rad-inn*1.6)+mouse.x*.12,side*((tall?3:5)*rad*(1-2*z1+z2*1.6)-out*.3));
  screenU.a.value=shots[z2>0?1:0];screenU.b.value=shots[z2>0?2:1];screenU.m.value=z2>0?z2:z1;
  const up=ss(q,.7,.92)*(1-out);pops.forEach((o,i)=>{o.visible=up>.002;o.position.z=.52+up*(i?1.9:1.1);o.scale.setScalar(1+up*.12)});
  const on=q<.29?0:q<.63?1:2;steps.forEach((e,i)=>e.classList.toggle('on',i===on))}

 rail.updateMatrixWorld(true);label(boom,c.i===2?1-ss(c.f,0,.25):0);
 if(c.i===3||c.i===2){const g=c.i===3?1:ss(c.f,.2,1);cards.forEach((e,i)=>{const k=(1-g)*(i%2?-1:1)*side;
   e.style.transform=`perspective(1100px) translate3d(${k*(tall?20:90)}px,${(1-g)*(60+i*20)+(still?0:Math.sin(t*1.1+i*1.7)*5)}px,0) rotateY(${side*(i%2?1:-1)*(tall?0:9)*g+mouse.x*4-k*30}deg) rotateX(${-mouse.y*4}deg)`});
  if(!still)waves.forEach((e,i)=>{const h=4+20*Math.abs(Math.sin(t*2.1+i*.9)*Math.sin(t*1.3+i*.37));e.setAttribute('y1',27-h);e.setAttribute('y2',27+h)})}

 renderer.render(scene,camera);
 // lower the resolution once or twice on slower devices
 if(born>3&&dt<.05){slow+=dt;if(++frames===60){if(slow/60>.024&&ratio>1){ratio=Math.max(1,ratio*.75);renderer.setPixelRatio(ratio)}slow=frames=0}}
}
layout();let wide=innerWidth,high=innerHeight;
addEventListener('resize',()=>{if(touch&&innerWidth===wide&&Math.abs(innerHeight-high)<140)return;wide=innerWidth;high=innerHeight;layout()});
document.fonts?.ready.then(lens);
renderer.setAnimationLoop(frame);
canvas.dataset.ready='1';
