import * as T from 'three';
import {RoundedBoxGeometry} from 'three/addons/geometries/RoundedBoxGeometry.js';
export function plug(low=false){
 const root=new T.Group(),pi=Math.PI,tau=2*pi;
 root.name="Single spark plug";
 let seed=136;
 const rand=()=> (seed=seed*16807%2147483647)/2147483647;
 function surface(name,color,metalness,roughness,grain=0){
   const mat=new T.MeshPhysicalMaterial({name,color,metalness,roughness,vertexColors:true});
   if(grain){
    const c=document.createElement('canvas');c.width=1024;c.height=512;
    const g=c.getContext('2d'),img=g.createImageData(1024,512);
    for(let y=0;y<512;y++){
     let streak=(rand()-.5)*.8+.13*Math.sin(y*1.51),v=0;
     for(let x=0;x<1024;x++){
      v=.88*v+.12*(rand()-.5);
      const i=(1024*y+x)*4;
      const a=187+((rand()-.5)*73+v*119+streak*grain);
      img.data.set([a,a,a,255],i);
     }
    }
    g.putImageData(img,0,0);
    for(let j=0;j<180;j++){
     g.fillStyle='rgba(20,20,20,'+(rand()*.28)+')';g.fillRect(rand()*1024,rand()*512,rand()*70,.4+rand()*.6)
    }
    for(let i=0;i<250;i++){
     const x=rand()*1024,y=rand()*512;
     g.strokeStyle='rgba(255,255,255,'+(rand()*.5)+')';
     g.lineWidth=.35+rand()*.68;g.beginPath();g.moveTo(x,y);g.lineTo(x+rand()*36,y+(rand()-.5)*11);g.stroke();
    }
    const t=new T.CanvasTexture(c);t.wrapS=t.wrapT=T.RepeatWrapping;t.anisotropy=8;
    mat.roughnessMap=t;
    mat.normalMap=normalMap(c,grain>40?.135:.21);
   }
   return mat;
 }
 function normalMap(c,scale){
   let w=c.width,h=c.height,ctx=c.getContext('2d'),p=ctx.getImageData(0,0,w,h).data;
   let b=document.createElement('canvas');b.width=w;b.height=h;ctx=b.getContext('2d');
   const img=ctx.createImageData(w,h);
   for(let i=0;i<p.length;i+=4){
    img.data[i]=128+scale*(p[i]-p[(i+4)%p.length]);
    img.data[i+1]=128+scale*(p[i]-p[(i+4*w)%p.length]);
    img.data[i+2]=255;img.data[i+3]=255;
   }
   ctx.putImageData(img,0,0);const t=new T.CanvasTexture(b);t.wrapS=t.wrapT=T.RepeatWrapping;t.anisotropy=8;return t;
 }
 const steel=surface('Nickel plated steel',0xd9d8d3,.983,.285,64);
 const satin=surface('Brushed shell',0xc3beb9,.98,.425,23);
 const cut=surface('Bright cut threads',0xd9d3c5,.985,.292,52);
 const shade=surface('Recessed steel',0x4c4744,.87,.4);
 const alloy=surface('Electrode alloy',0xaba69d,.84,.44,22);
 const seal=surface('Compression seal',0x979088,.95,.36,50);
 const ceramic=surface('Glazed alumina',0xf7f5ec,0,.265);
 ceramic.clearcoat=.64;ceramic.clearcoatRoughness=.086;ceramic.ior=1.48;
 const core=surface('Unglazed alumina',0xf3e4c8,0,.47);
 const platinum=surface('Fine electrode',0xe4e0d6,.97,.19);
 function add(name,g,m){
  if(!g.attributes.color)g.setAttribute('color',new T.BufferAttribute(new Float32Array(g.attributes.position.count*3).fill(1),3));
  const o=new T.Mesh(g,m);o.name=name;root.add(o);return o;
 }
 function grid(name,m,n,h,fn){
  let pos=[],col=[],uv=[],ind=[];
  for(let j=0;j<h;j++)for(let i=0;i<=n;i++){
   const u=i/n,a=u*tau;
   let [r,y,s=1,v=j/(h-1),x=r*Math.sin(a),z=r*Math.cos(a)]=fn(a,j,u);
   pos.push(x,y,z);col.push(s,s,s);uv.push(u,v);
   const k=j*(n+1)+i;if(j&&i)ind.push(k-n-2,k-n-1,k,k-n-2,k,k-1);
  }
  const g=new T.BufferGeometry();
  for(const [key,data,len] of [['position',pos,3],['color',col,3],['uv',uv,2]])g.setAttribute(key,new T.Float32BufferAttribute(data,len));
  g.setIndex(ind);g.computeVertexNormals();
  const normals=g.attributes.normal;
  for(let j=0;j<h;j++){
    let i=j*(n+1),v=new T.Vector3().fromBufferAttribute(normals,i).add(new T.Vector3().fromBufferAttribute(normals,i+n)).normalize();
    normals.setXYZ(i,v.x,v.y,v.z);normals.setXYZ(i+n,v.x,v.y,v.z)
  }
  return add(name,g,m)
 }
 function lathe(name,m,p,n=128){
  let d=[0];for(let j=1;j<p.length;j++)d.push(d[j-1]+Math.hypot(p[j][0]-p[j-1][0],p[j][1]-p[j-1][1]));
  return grid(name,m,n,p.length,(a,j)=>[p[j][0],p[j][1],p[j][2]??1,d[j]/d.at(-1)]);
 }
 lathe('Deep firing cavity',shade,[[0,-19],[3.9,-19,.1],[4.45,-24.7,.3],[4.67,-25.15,.6],[5.05,-25.23],[5.25,-25],[5.25,-19]]);
 lathe('Firing end face',satin,[[4.5,-24.92,.3],[4.7,-25.22],[4.83,-25.3],[5.67,-25.3],[5.93,-25.17],[6.22,-24.77],[6.22,-24.45],[5.95,-24.45],[4.5,-24.92]]);
 lathe('Insulator nose',core,[[.7,-26.7,.55],[1.55,-26.7],[1.77,-26.58],[1.96,-26.35],[2.22,-25.6],[2.55,-24.1,.73],[2.96,-21.2,.29],[3.4,-18,.1]]);
 lathe('Centre post',alloy,[[0,-27.22],[.87,-27.22],[1.04,-27.13],[1.04,-26.9],[1,-26.5,.45]]);
 lathe('Fine wire centre',platinum,[[0,-28.08],[.33,-28.08],[.38,-28.03],[.38,-27.22],[.48,-27.15,.65]]);
 // Bent ground strap. Sweep a filleted rectangular section along the bend.
 const path=[];
 for(let b of [0,.06,.14,1.76,2.02])path.push([5.55,-25-b,0,b===0?.55:1]);
 for(let i=1;i<=28;i++){const a=i*pi/56;path.push([2.9+2.65*Math.cos(a),-27.02-2.65*Math.sin(a),a,1])}
 for(let x of [2.55,1,0,-.85,-.98,-1.04])path.push([x,-29.67,pi/2,1]);
 const strap=grid('Curved ground electrode',alloy,36,path.length,(a,j,u)=>{
   const [x,y,b]=path[j],k=Math.round(u*36)%36,q=Math.floor(k/9),t=q*pi/2+k%9*pi/16;
   const w=[1,-1,-1,1][q]*.51+.13*Math.cos(t),z=[1,1,-1,-1][q]*1.07+.13*Math.sin(t);
   let taper=j===path.length-1?.84:j===path.length-2?.965:1;
   return [0,y-w*taper*Math.sin(b),j===0?.6:1,j/path.length,x+w*taper*Math.cos(b),taper*z];
 });
 const weld=add('Weld at ground junction',new RoundedBoxGeometry(1.5,.73,2.66,5,.29),alloy);
 weld.position.set(5.48,-25.27,0);
 const cap=add('Ground contact end',new RoundedBoxGeometry(.31,1.245,2.31,4,.12),alloy);cap.position.set(-.98,-29.67,0);
 lathe('Contact pad',platinum,[[0,-29.08],[.67,-29.08],[.62,-28.97],[.5,-28.94],[0,-28.94]],64);
 const pitch=1.25,steps=16;
 const profile=[0,.015,.08,.21,.35,.49,.62,.73,.76,.76,.735,.61,.455,.30,.15,.04];
 grid('Continuous helical thread',cut,low?72:176,steps*32+1,(a,j,u)=>{
   const y=-25.12+j/(steps*2)*pitch;
   const amp=T.MathUtils.smoothstep(y,-25,-23.65)*(1-T.MathUtils.smoothstep(y,-7.7,-6.38));
   const phase=(j*.5+steps*(1-u))%steps,k=Math.floor(phase);const f=T.MathUtils.lerp(profile[k],profile[(k+1)%steps],phase-k);
   return [6.22+amp*f-Math.max(0,-24.67-y)*.86,y,Math.min(1,.26+f*1.18)*T.MathUtils.smoothstep(y,-27,-24.6)*(1-.4*T.MathUtils.smoothstep(y,-7.2,-6)),(y+26)/10];
 });
 lathe('Thread relief',satin,[[6.17,-7,.52],[6.24,-6.7],[6.29,-6.36],[6.46,-6.18,.65],[6.89,-6.02,.58],[6.96,-4]]);
 lathe('Folded sealing washer',seal,[[6.4,-6.08,.43],[7.72,-6.08],[8.17,-6.14],[8.69,-6.14],[8.87,-6.07],[8.95,-5.97],[8.95,-5.78],[8.89,-5.7],[8.15,-5.58,.4],[8.1,-5.3,.3],[8.79,-5.18],[8.93,-5.07],[8.93,-4.78],[8.84,-4.63],[8.4,-4.48,.65],[6.4,-4.42,.36]]);
 lathe('Seat shadow',shade,[[6.7,-5.67],[8.72,-5.64],[8.72,-5.24],[7.68,-4.45],[8.87,-4.43],[8.87,-4.17]]);
 lathe('Turned seat',steel,[[6,-4.41,.46],[8.9,-4.41],[9.16,-4.33],[9.35,-4.12],[9.35,-3.52],[9.32,-3.47],[9.18,-3.41,.65],[9.18,-3.3,.65],[9.34,-3.24],[9.35,-3.17],[9.35,-.61],[9.27,-.45],[8.9,-.29],[8.88,-.18],[8.96,-.04],[8.92,.15],[8.75,.3],[7.6,.39,.84],[7.25,.62,.76],[7.12,.96,.75],[7.12,2.24,.58],[7.33,2.65,.51],[7.7,2.85,.45]]);
 lathe('Machined relief',steel,[[7.07,1.91,.6],[7.18,1.96],[7.19,2.03],[7.13,2.09,.68],[7.08,2.12]]);
 lathe('Sealing lip',cut,[[8.39,-5.59,.45],[8.67,-5.54,.56],[8.79,-5.43],[8.79,-5.39],[8.7,-5.28,.6],[8.39,-5.22,.36]]);
 const hp=[[2.52,7.02,.58],[2.56,7.8,.8],[2.64,8.05],[2.77,8.28],[3.15,8.9],[3.35,9.25],[3.44,9.42],[3.6,10],[9.25,10],[9.48,9.52],[9.59,9.19],[9.9,8.66],[10.18,8.24],[10.34,8.03],[10.42,7.9],[10.48,7.46],[10.5,6.59,.55]];
 const nut=grid('Six flats with turned chamfers',satin,288,hp.length,(a,j)=>{
  const [y,lim,c]=hp[j],b=(a+pi/6)%(pi/3)-pi/6,arc=.58;
  const corner=(8-arc)/Math.cos(pi/6),angle=pi/6-Math.abs(b);
  const flat=8/Math.cos(b),d=corner*Math.sin(angle);
  const r=angle<.035?corner*Math.cos(angle)+Math.sqrt(Math.max(0,arc*arc-d*d)):flat;
  const v=Math.max(0,.12-Math.abs(r-lim));
  return [Math.min(lim,r)-v*v/.48,y,c??1,(y-2)/9];
 });nut.rotation.y=.25;
 lathe('Swaged collar',steel,[[6.86,10.12,.59],[7.32,10.53],[7.33,10.68],[7.16,10.83],[7.07,11.04],[7.08,11.78],[7.05,11.94],[6.87,12.22],[6.61,12.52],[6.17,12.75],[5.62,12.84],[5.5,12.82,.44],[5.45,12.34,.32]]);
 lathe('Collar joint',shade,[[5.23,12.19],[5.59,12.42],[5.6,12.74],[5.29,12.77]]);
 const porcelain=[[5.3,12.34,.32],[5.38,12.78,.57],[5.38,12.97,.82],[5.38,13.46],[5.38,23.02],[5.37,23.55],[5.31,23.91],[5.17,24.21],[4.96,24.49],[4.78,24.68],[4.73,24.87]];
 for(let i=0;i<6;i++)for(let j=1;j<=20;j++){
   const t=tau*j/20,k=(1-Math.cos(t))/2;
   porcelain.push([4.73+.87*(k**.82),24.87+2.65*(i+j/20),.64+.36*k]);
 }
 porcelain.push([4.64,41.08],[4.59,41.38],[4.58,42.9],[4.56,43.18],[4.43,43.46],[4.2,43.61],[3.94,43.68],[2.87,43.7,.78],[2.76,43.67,.5],[2.7,43.44,.47]);
 const body=lathe('Vitreous porcelain insulator',ceramic,porcelain,192);
 const decal=document.createElement('canvas');decal.width=2048;decal.height=2048;
 const g=decal.getContext('2d');
 g.fillStyle='#fff';g.fillRect(0,0,2048,2048);
 const uvs=body.geometry.attributes.uv;
 const yFor=y=>2048*(1-uvs.getY(3*193)-(y-13.46)*(uvs.getY(4*193)-uvs.getY(3*193))/(23.02-13.46));
 g.fillStyle='#153f73';for(let [y,s] of [[14.9,11],[15.4,4],[22.3,12],[21.8,4]])g.fillRect(0,yFor(y),2048,s);
 g.textAlign='center';g.textBaseline='middle';g.font='bold 119px Arial';g.fillStyle='#183255';
 for(let x of [0,1024,2048]){
  g.save();g.translate(x,yFor(18.55));g.scale(1,.89);g.fillText('IRIDIUM',0,0);g.restore();
 }
 for(let i=0;i<26000;i++){
   g.fillStyle='rgba(244,242,230,'+(.15+rand()*.55)+')';g.fillRect(rand()*2048,rand()*2048,rand()*1.6,rand()*1.6)
 }
 ceramic.map=new T.CanvasTexture(decal);ceramic.map.colorSpace=T.SRGBColorSpace;ceramic.map.anisotropy=8;
 lathe('Terminal foot',shade,[[2.59,43.45],[2.93,43.65],[2.96,43.87],[2.75,44.1]]);
 lathe('Terminal stud',steel,[[2.7,43.7,.57],[3.22,43.78],[3.29,43.91],[3.29,44.67],[3.2,44.78],[2.42,44.87],[2.27,44.98],[2.2,45.19,.78],[2.2,46.73,.8],[2.24,46.91],[2.41,47.1],[3.02,47.6],[3.22,47.94],[3.3,48.38],[3.3,51.2],[3.25,51.68],[3.07,52.12],[2.86,52.38],[2.45,52.64],[1.81,52.77],[1.33,52.77],[1.25,52.68,.6],[1.1,52.55],[0,52.55]]);
 return root;
}
