# Web集群项目

> WEB集群项目：  
> 使用 Nginx 搭建 web 集群，动态页面由 PHP 和 Tomcat 集群解析  
> 使用 NFS 存放网页  
> 将访问日志存放在计算节点的 /var/weblog 目录下，通过ELK集群分析日志  
> 弹性部署 PHP、Tomcat 集群服务

```mermaid
flowchart LR
subgraph K[Kubernetes]
  WS1([nginx-php<br>service]):::S;WS2([nginx-tomcat<br>service]):::S
  I([ingress]):::I --> WS1 & WS2
  WS1 ---> WEB1[(nginx)] & WEB2[(nginx)] -.-> PS1([php<br>service]):::S
  WS2 ---> WEB3[(nginx)] & WEB4[(nginx)] -.-> PS2([tomcat<br>service]):::S
  PS1 ---> PHP1[(PHP)] & PHP2[(PHP)] & PHP3[(PHP)]
  PS2 ---> TM1[(tomcat)] & TM2[(tomcat)] & TM3[(tomcat)]
end
WEB1 & PHP1 & PHP2 & PHP3 & WEB2 & WEB3 & TM1 & TM2 & TM3 & WEB4 o-.-o NFS{{NFS Server}}:::NFS
WEB1 & PHP1 & PHP2 & PHP3 & WEB2 & WEB3 & TM1 & TM2 & TM3 & WEB4 o-.-o Mysql{{Mysql Server}}:::Mysql
U((Client)):::User o--o I
classDef I fill:#009000,color:#ffffff,stroke:#f06080,stroke-width:3px;
classDef NFS fill:#ccf,stroke:#f66,stroke-width:3px,stroke-dasharray:0,0
classDef User fill:#ccddee,color:#000000,stroke:#555555,stroke-width:3px;
classDef S fill:#ffaa00,color:#3333ff,stroke:#303030,stroke-width:3px;
classDef Pod fill:#ccffbb,color:#000000,stroke-width:3px,stroke-dasharray:0,0
class WEB1,WEB2,WEB3,WEB4,PHP1,TM1 Pod
classDef vPod fill:#aaeeaa,color:#000000,stroke-width:3px,stroke:#f00000,stroke-dasharray:10,0
class PHP2,PHP3,TM2,TM3 vPod
classDef Kubernetes fill:#ffffc0,color:#ff00ff,stroke-width:4px
class K Kubernetes
subgraph Z[ELK]
 WEB1[(nginx)] & WEB2[(nginx)] -.-> PS10(Logstash)
 WEB3[(nginx)] & WEB4[(nginx)] -.-> PS10
 PS10 -.-> PS11(Elastic Cluster) -.-> ps12(Kibana)
end
```

## 基于 JumpServer + Harbor + Kubernetes 搭建集群

### 集群镜像编排

| 主机   | IP             | 功能     |
| ------ | -------------- | -------- |
| Harbor | 172.23.199.161 | 镜像仓库 |

#### 搭建镜像仓库

| [Harbor版本 ](https://github.com/goharbor/harbor/releases) | [Docker版本 ](https://download.docker.com/linux/static/stable/x86_64/) | [docker-compose版本]([https://github.com/docker/compose/releases/](https://github.com/docker/compose/releases/download/v2.29.7/docker-compose-linux-x86_64)) |
| ---------------------------------------------------------- | ------------------------------------------------------------ | ------------------------------------------------------------ |
| 2.11.2                                                     | 26.1.4                                                       | 26.1.4                                                       |

```shell
#压缩包安装docker,docker-compose
[root@Harbor ~]# mkdir -p /docker/download
#传Docker,compose到主机
[root@Harbor ~]# rz
[root@Harbor ~]# mv * /docker/download/
[root@Harbor ~]# cd /docker/download
[root@Harbor download]# ls
docker-26.1.4.tgz  docker-compose-linux-x86_64

#安装docker
[root@Harbor download]# tar -xf docker-26.1.4.tgz 
[root@Harbor download]# cp docker/* /usr/bin/
#添加用户组，工作目录
[root@Harbor download]# groupadd docker
[root@Harbor download]# mkdir -p /etc/docker
[root@Harbor download]# mkdir -p /var/lib/docker
#配置镜像加速
[root@Harbor download]# vim /etc/docker/daemon.json
#自动补全
[root@Harbor download]# vim /etc/bash_completion.d/docker
[root@Harbor download]# chmod +x /etc/bash_completion.d/docker
[root@Harbor download]# source /etc/bash_completion.d/docker

#docker-compose
[root@Harbor download]# cp docker-compose /usr/bin/docker-compose
[root@Harbor download]# chmod +x /usr/bin/docker-compose

#Harbor
[root@Harbor download]# rz
[root@Harbor download]# tar -xf harbor-offline-installer-v2.11.2.tgz 
[root@Harbor download]# cd harbor/
[root@Harbor harbor]# cp harbor.yml.tmpl harbor.yml
[root@Harbor harbor]# vim harbor.yml
hostname: myharbor					
http:
  port: 80
  ....			#https不用，注释
[root@Harbor harbor]# ./install.sh 
...
[+] Running 10/10
...
#检查
[root@Harbor harbor]# docker-compose ps
#访问测试
```

#### 镜像编排

```shell
#基础镜像
[root@Harbor harbor]# docker pull swr.cn-north-4.myhuaweicloud.com/ddn-k8s/docker.io/centos:centos7.9.2009
[root@Harbor download]# docker tag eeb6ee3f44bd centos7:basic
[root@Harbor download]# docker rmi swr.cn-north-4.myhuaweicloud.com/ddn-k8s/docker.io/centos:centos7.9.2009

#基础yum配置
[root@Harbor download]# docker run -it centos7:basic
[root@7b954943770d /]# vi /etc/yum.repos.d/soft.repo

#提交
[root@Harbor download]# docker commit 7b954943770d centos7:latest
[root@Harbor download]# docker rm 7b954943770d
```

[nginx]()

```shell
#源码编译安装
[root@Harbor download]# wget https://nginx.org/download/nginx-1.24.0.tar.gz
[root@Harbor download]# yum -y install gcc make openssl-devel pcre-devel
[root@Harbor download]# tar -xf nginx-1.24.0.tar.gz 
[root@Harbor download]# cd nginx-1.24.0/
[root@Harbor nginx-1.24.0]# ./configure --with-http_ssl_module
[root@Harbor nginx-1.24.0]# make install

#打包软件
[root@Harbor nginx-1.24.0]# tar zcf nginx.tgz -C  /usr/local nginx
[root@Harbor nginx-1.24.0]# mv nginx.tgz ..
[root@Harbor nginx-1.24.0]# cd ..

#镜像编排
[root@Harbor download]# vim Dockerfile
FROM centos7:latest
RUN yum install -y pcre openssl && useradd nginx && yum clean all
ADD nginx.tgz /usr/local/
WORKDIR /usr/local/nginx/html
EXPOSE 8081						
#这里变端口是为了防止测试时与harbor冲突，实际不用变
CMD ["/usr/local/nginx/sbin/nginx","-g","daemon off;"]
[root@Harbor download]# docker build -t nginx:latest .

#测试
[root@Harbor download]# docker run -itd --name nginx1 nginx:latest
[root@Harbor download]# docker exec -it nginx1 /bin/bash
[root@a5e69b778b2a html]# yum -y install net-tools
[root@a5e69b778b2a html]# netstat -ntulp | grep 80
```

phpfpm

```shell
[root@Harbor download]# vim Dockerfile
FROM centos7:latest
RUN yum -y install php-fpm && yum clean all
EXPOSE 9000
CMD ["/usr/sbin/php-fpm","--nodaemonize"]
[root@Harbor download]# docker build -t phpfpm:latest -f ./Dockerfile .

#测试
[root@Harbor download]# docker run -itd --name phpfpm phpfpm:latest
[root@Harbor download]# docker exec -it phpfpm /bin/bash
[root@21bfbd629969 /]# yum -y install net-tools
[root@21bfbd629969 /]# netstat -ntulp
[root@Harbor download]# docker rm -f  phpfpm
```

[Tomcat](https://dlcdn.apache.org/tomcat/tomcat-9/v9.0.115/bin/apache-tomcat-9.0.115.tar.gz)+[OpenJDK](https://github.com/adoptium/temurin11-binaries/releases/download/jdk-11.0.23%2B7/OpenJDK11U-jdk_x64_linux_hotspot_11.0.23_9.tar.gz)

```shell
FROM centos7:latest
ADD OpenJDK11U-jdk_x64_linux_hotspot_11.0.23_9.tar.gz /usr/local/
RUN mv /usr/local/jdk-11.0.23+9 /usr/local/openjdk
RUN chmod +x /usr/local/openjdk/bin/*
ADD apache-tomcat-9.0.115.tar.gz /usr/local/
RUN mv /usr/local/apache-tomcat-9.0.115 /usr/local/tomcat
RUN chmod +x /usr/local/tomcat/bin/*.sh
ENV JAVA_HOME=/usr/local/openjdk
ENV JRE_HOME=$JAVA_HOME  
ENV CATALINA_HOME=/usr/local/tomcat
ENV PATH=$PATH:$JAVA_HOME/bin:$CATALINA_HOME/bin
EXPOSE 8080
WORKDIR /usr/local/tomcat
CMD ["bin/catalina.sh", "run"]
[root@Harbor download]# docker build -t tomcat:latest .

#测试
[root@Harbor download]# docker run -itd --name tomcat tomcat:latest
[root@Harbor download]# docker exec -it tomcat /bin/bash
[root@ae701d8cf4e7 tomcat]# yum -y install net-tools
[root@ae701d8cf4e7 tomcat]# netstat -ntulp | grep 8080
```

#### 上传镜像

```shell
[root@Harbor download]# echo "172.23.199.161 harbor" >> /etc/hosts
[root@Harbor download]# vim /etc/docker/daemon.json
{
    "exec-opts": ["native.cgroupdriver=systemd"],
    "registry-mirrors": ["http://myharbor:80"],
    "insecure-registries":["http://myharbor:80","172.23.199.161:80"]
}
#重启

#打标签
[root@Harbor download]# docker tag phpfpm:latest myharbor:80/library/phpfpm:latest
[root@Harbor download]#docker tag tomcat:latest myharbor:80/library/tomcat:latest
[root@Harbor download]# docker tag centos7:latest myharbor:80/library/centos7:latest
[root@Harbor download]# docker tag nginx:latest myharbor:80/library/nginx:latest

#登录
[root@Harbor download]# docker login http://harbor:80

#上传
[root@Harbor download]# docker push myharbor:80/library/nginx:latest
[root@Harbor download]# docker push myharbor:80/library/phpfpm:latest
[root@Harbor download]# docker push myharbor:80/library/tomcat:latest
[root@Harbor download]# docker push myharbor:80/library/centos7:latest
```

![image-20260117221702174](./Web%E9%9B%86%E7%BE%A4%E9%A1%B9%E7%9B%AE.assets/image-20260117221702174.png)

#### k8s镜像

注：此步骤在安装kubeadm后执行

```shell
#Master查看需要的镜像（这里用的k8s版本是1.34.2）
[root@Master ~]# kubeadm config images list --kubernetes-version v1.34.2

#拉取所需镜像
vim pull-push-images.sh
#!/bin/bash
IMAGES=(
    "kube-controller-manager:v1.34.2"
    "kube-apiserver:v1.34.2"
    "kube-scheduler:v1.34.2"
    "kube-proxy:v1.34.2"
    "etcd:3.6.5-0"
)

for image in "${IMAGES[@]}"; do
    # 拉取
    docker pull swr.cn-north-4.myhuaweicloud.com/ddn-k8s/registry.k8s.io/${image}
    
    # 重新标记
    docker tag swr.cn-north-4.myhuaweicloud.com/ddn-k8s/registry.k8s.io/${image} myharbor:80/library/${image}
    
    # 推送
    docker push myharbor:80/library/${image}
    
done

 	# 拉取
    docker pull swr.cn-north-4.myhuaweicloud.com/ddn-k8s/registry.k8s.io/coredns/coredns:v1.12.1-linuxarm64

    # 重新标记
    docker tag swr.cn-north-4.myhuaweicloud.com/ddn-k8s/registry.k8s.io/coredns/coredns:v1.12.1-linuxarm64 myharbor:80/library/coredns:v1.12.1
    # 推送
    docker push myharbor:80/library/coredns:v1.12.1
    
	# 拉取
    docker pull swr.cn-north-4.myhuaweicloud.com/ddn-k8s/registry.k8s.io/pause:3.10.1-linuxarm64
    # 重新标记
    docker tag swr.cn-north-4.myhuaweicloud.com/ddn-k8s/registry.k8s.io/pause:3.10.1-linuxarm64  myharbor:80/library/pause:3.10.1
    # 推送
    docker push myharbor:80/library/pause:3.10.1 
    
    # 拉取Flannel
    docker pull swr.cn-north-4.myhuaweicloud.com/ddn-k8s/docker.io/flannel/flannel:v0.24.4
    docker pull swr.cn-north-4.myhuaweicloud.com/ddn-k8s/docker.io/flannel/flannel-cni-plugin:v1.5.1-flannel1
    # 重新标记
    docker tag swr.cn-north-4.myhuaweicloud.com/ddn-k8s/docker.io/flannel/flannel:v0.24.4 myharbor:80/library/flannel:v0.24.4
    docker tag swr.cn-north-4.myhuaweicloud.com/ddn-k8s/docker.io/flannel/flannel-cni-plugin:v1.5.1-flannel1 myharbor:80/library/flannel-cni-plugin:v1.5.1
    # 推送
    docker push myharbor:80/library/flannel-cni-plugin:v1.5.1
    docker push myharbor:80/library/flannel:v0.24.4
    

#运行脚本
chmod +x pull-push-images.sh
./pull-push-images.sh
```

### Kubernetes

项目使用容器：**Docker**，组件：**[CRI-DOCKER]([Release v0.3.21 · Mirantis/cri-dockerd](https://github.com/Mirantis/cri-dockerd/releases/tag/v0.3.21)),服务文件**

使用的k8s版本：[v1.34.2](https://dl.k8s.io/v1.34.2/kubernetes-server-linux-amd64.tar.gz)

| 主机名 | IP                            | 功能        |
| ------ | ----------------------------- | ----------- |
| Master | 172.26.215.231                | k8s控制节点 |
| web1~3 | 172.26.215.232~172.26.215.234 | k8s计算节点 |

#### Master+worker1~3

```shell
#上传cri-docker压缩包到所有节点

#基础配置
cat >> /etc/hosts <<EOF
172.26.215.231 master
172.26.215.232 worker1
172.26.215.233 worker2
172.26.215.234 worker3
172.23.199.161 myharbor
EOF
swapoff -a
yum install -y ntpdate
ntpdate ntp.aliyun.com


#docker安装
yum install -y docker-ce-24.0.9 docker-ce-cli-24.0.9
groupadd docker
mkdir -p /etc/docker
mkdir -p /var/lib/docker
cat > /etc/docker/daemon.json << EOF
{
    "exec-opts": ["native.cgroupdriver=systemd"],
    "registry-mirrors": [],
    "insecure-registries":["myharbor:80","172.23.199.161:80"]
}
EOF
vim /usr/lib/systemd/system/docker.service
#修改：
ExecStart=/usr/bin/dockerd --containerd=/run/containerd/containerd.sock
#启服务
systemctl enable docker --now


#cri-docker
tar -xf cri-dockerd-0.3.21.amd64.tgz
cd cri-dockerd
cp cri-dockerd /usr/local/bin/
#修改并分配配置文件和服务文件
#启动服务
systemctl enable cri-docker.service --now



#kube组件
cat <<EOF | sudo tee /etc/yum.repos.d/kubernetes.repo
[kubernetes]
name=Kubernetes
baseurl=https://pkgs.k8s.io/core:/stable:/v1.34/rpm/
enabled=1
gpgcheck=1
gpgkey=https://pkgs.k8s.io/core:/stable:/v1.34/rpm/repodata/repomd.xml.key
EOF
yum install -y kubelet-1.34.2 kubeadm-1.34.2 kubectl-1.34.2
systemctl enable --now kubelet.service
#自动补全
source <(kubeadm completion bash|tee /etc/bash_completion.d/kubeadm)
source <(kubectl completion bash|tee /etc/bash_completion.d/kubectl)


#代理负载均衡
yum install -y ipvsadm ipset nfs-utils

#内核模块
for i in overlay br_netfilter;do
    modprobe ${i}
    echo "${i}" >>/etc/modules-load.d/containerd.conf
done

#登录
docker login myharbor:80
```

#### Master

```shell
kubeadm init \
  --apiserver-advertise-address=172.26.215.231 \
  --image-repository=myharbor:80/library \
  --kubernetes-version=v1.34.2 \
  --pod-network-cidr=10.244.0.0/16 \
  --service-cidr=10.96.0.0/12 \
  --cri-socket=unix:///var/run/cri-dockerd.sock \
  --ignore-preflight-errors=all
#配置文件初始化
[root@Master ~]# vim kubeadm-config.yaml
---
apiVersion: kubeadm.k8s.io/v1beta4
kind: InitConfiguration
localAPIEndpoint:
  advertiseAddress: "172.23.199.163"
  bindPort: 6443
nodeRegistration:
  criSocket: "unix:///var/run/cri-dockerd.sock"
  imagePullPolicy: IfNotPresent
  name: "master"

---
apiVersion: kubeadm.k8s.io/v1beta4
kind: ClusterConfiguration
kubernetesVersion: "v1.34.2"
controlPlaneEndpoint: "172.23.199.163:6443"
imageRepository: "myharbor:80/library"
clusterName: "kubernetes"
networking:
  serviceSubnet: "10.96.0.0/12"
  podSubnet: "10.244.0.0/16"
  dnsDomain: "cluster.local"
apiServer:
  extraArgs:
  - name: "advertise-address"
    value: "172.23.199.163"
  - name: "authorization-mode"
    value: "Node,RBAC"
controllerManager:
  extraArgs:
  - name: "node-cidr-mask-size"
    value: "24"
  - name: "bind-address"
    value: "0.0.0.0"
scheduler:
  extraArgs:
  - name: "bind-address"
    value: "0.0.0.0"
etcd:
  local:
    dataDir: "/var/lib/etcd"
    
#初始化
kubeadm init \
  --apiserver-advertise-address=172.26.215.231 \
  --image-repository=registry.aliyuncs.com/google_containers \
  --kubernetes-version=v1.34.2 \
  --pod-network-cidr=10.244.0.0/16 \
  --service-cidr=10.96.0.0/12 \
  --cri-socket=unix:///var/run/cri-dockerd.sock \
  --upload-certs \
  --ignore-preflight-errors=all \
  --v=5
  
#管理配置
# 复制管理员配置文件
mkdir -p $HOME/.kube
cp -i /etc/kubernetes/admin.conf $HOME/.kube/config
chown root:root $HOME/.kube/config

#检验
[root@Master ~]# kubectl cluster-info
Kubernetes control plane is running at  
...
[root@Master ~]# kubectl get nodes
NAME     STATUS     ROLES           AGE   VERSION
master   NotReady   control-plane   13m   v1.34.2
```

##### 获取Token

```shell
#删除限时token
[root@Master ansible]# kubeadm token list
[root@Master ansible]# kubeadm token delete lfo320.5ob9svx0zl5d5vvb
bootstrap token "lfo320" deleted
..

#生成token
[root@Master ansible]# kubeadm token create --ttl=0 --print-join-command
```

#### 计算节点

```shell
#使用上面的命令加入集群
[root@worker1~3 ~]# kubeadm join 172.26.215.231:6443 --token qdo40u.ntflpsgkzeqn7dov --discovery-token-ca-cert-hash sha256:8b12bd6aeee6876511c0c2e3bdc0965d74e48bf822eb60a407afc830f6dca47d --cri-socket=unix:///var/run/cri-dockerd.sock
```

#### 集群通信

下载flannel镜像与[资源对象文件]([raw.githubusercontent.com/flannel-io/flannel/master/Documentation/kube-flannel.yml](https://raw.githubusercontent.com/flannel-io/flannel/master/Documentation/kube-flannel.yml))

```shell
#修改flannel资源对象文件
[root@Master ~]# vim kube-flannel.yml
#/image修改
image: myharbor:80/library/flannel-cni-plugin:v1.5.1
image: myharbor:80/library/flannel:v0.24.4
image: myharbor:80/library/flannel:v0.24.4:wq
#/Network修改（与初始化的一致）
"Network": "10.244.0.0/16"

#部署插件
[root@Master ~]# kubectl apply -f kube-flannel.yml

#节点状态
[root@Master ~]# kubectl get nodes
NAME      STATUS   ROLES           AGE   VERSION
master    Ready    control-plane   16h   v1.34.2
worker1   Ready    <none>          15h   v1.34.2
worker2   Ready    <none>          15h   v1.34.2
worker3   Ready    <none>          15h   v1.34.2
```

### 存储服务

| 主机 | IP             | 功能                             |
| ---- | -------------- | -------------------------------- |
| NFS  | 172.26.215.230 | 提供网站所需的配置文件，项目文件 |

```shell
[root@NFS ~]# yum install -y nfs-utils rpcbind

#网站共享文件目录
[root@NFS ~]# mkdir -p /nfs_share/web
[root@NFS ~]# chown -R nobody:nobody /nfs_share/web/
[root@NFS ~]# chmod -R 755 /nfs_share/web/
[root@NFS ~]# echo "This is a web page from nfs(172.26.215.230)" > /nfs_share/web/index.html

#配置
[root@NFS ~]# vim /etc/exports
/nfs_share/web 172.26.215.0/20(rw,sync,no_root_squash,no_all_squash)
#加载
[root@NFS ~]# exportfs -r
[root@NFS ~]# exportfs -v
/nfs_share/web	172.26.215.0/20(sync,wdelay,hide,no_subtree_check,sec=sys,rw,secure,no_root_squash,no_all_squash)

#开机自启
[root@NFS ~]# systemctl enable --now rpcbind
[root@NFS ~]# systemctl enable --now nfs-server
```

#### 建立与kubernetes的连接

不使用NFS卷，利用 PV 与 PVC关联外部的NFS服务器（冲浪时发现一个更现代的技术叫“NFS Provisioner”)

##### 创建PV

```shell
#PV资源配置文件
[root@Master ~]# vim pv-web.yaml
---
apiVersion: v1
kind: PersistentVolume
metadata:
  name: nfs-web-pv
  labels:
    type: nfs
spec:
  capacity:
    storage: 10Gi
  volumeMode: Filesystem
  accessModes:
    - ReadWriteMany
  persistentVolumeReclaimPolicy: Retain
  storageClassName: nfs
  mountOptions:
    - hard
    - nfsvers=4.2
    # 禁用属性缓存
    - noac
    # 同步写入
    - sync
    # 不缓存目录属性
    - actimeo=5
  nfs:
    path: /nfs_share/web	 #网站文件夹路径
    server: 172.26.215.230   #NFS服务器 IP
    
[root@Master ~]# kubectl apply -f pv-web.yaml
[root@Master ~]# kubectl get persistentvolume
NAME         CAPACITY   ACCESS MODES   RECLAIM POLICY   STATUS      CLAIM   STORAGECLASS   VOLUMEATTRIBUTESCLASS   REASON   AGE
nfs-web-pv   10Gi       RWX            Retain           Available           nfs            <unset>                          14s
```

##### 创建PVC

```shell
[root@Master ~]# vim pvc-web.yaml
---
kind: PersistentVolumeClaim
apiVersion: v1
metadata:
  name: pvc-web
  namespace: web-apps	#指定名称空间
spec:
  storageClassName: nfs
  volumeMode: Filesystem		
  accessModes:					
    - ReadWriteMany
  resources:				
    requests:
      storage: 5Gi
  selector:
    matchLabels:
      type: nfs
 
[root@Master ~]# kubectl apply -f pvc-web.yaml 
[root@Master ~]# kubectl get persistentvolumeclaims 
[root@Master ~]# kubectl get persistentvolumeclaims -n web-apps
NAME      STATUS   VOLUME       CAPACITY   ACCESS MODES   STORAGECLASS   VOLUMEATTRIBUTESCLASS   AGE
pvc-web   Bound    nfs-web-pv   10Gi       RWX            nfs            <unset>                 15s
```

注：这里只做了大目录的示例（即所有使用该pvc的访问路径都是/nfs_share/web/），根据实际情况使用 **subpath** 调整。

### 网站集群部署

```shell
#确认集群的一些信息
[root@Master ~]# kubectl get cm kubeadm-config -n kube-system -o yaml | grep -A 3 -i  networking
    networking:
      dnsDomain: cluster.local
      podSubnet: 10.244.0.0/16
      serviceSubnet: 10.96.0.0/12
```

#### Nginx+PHP的Deployment管理

在NFS服务器上，为其创建相应的共享目录，结构大致如下(创建后记得要修改所有者和所属组)

```shell
[root@NFS web]# chown -R nobody:nobody /nfs_share/web
[root@NFS web]# chmod -R 755 /nfs_share/web/
```

```
/nfs_share/web/                      # PV 挂载的根目录
├── nginx-php/                       # 网站项目目录
│   ├── data/                        # 网站数据
│   │   ├── html/                    # 网站文件目录
│   │   │   ├── index.php
│   │   │   ├── ..
│   │   │   ..
│   │   │   
│   │   └── uploads/                 # 用户上传目录
│   │
│   ├── config/                      # 配置文件目录
│   │   ├── nginx/
│   │   │   ├── default.conf         # Nginx 主配置
│   │   │   ├── ssl/                 # SSL证书
│   │   │   └── sites-available/     # 站点配置
│   │   ├── php/
│   │   │   ├── php.ini              # PHP 配置
│   │   │   ├── php-fpm.conf         # PHP-FPM 配置
│   │   │   └── conf.d/              # 扩展配置
│   │   └── mysql/                   # MySQL 配置（如有）
│   │
│   ├── logs/                        # 日志目录
│   │   ├── nginx/
│   │   │   ├── access.log
│   │   │   └── error.log
│   │   ├── php/
│   │   │   ├── php-fpm.log
│   │   │   └── php-error.log
│   │   └── app/                     # 应用日志
│   │
│   ├── tmp/                         # 临时文件
│   │   ├── nginx/
│   │   ├── php/
│   │   └── sessions/                # PHP 会话文件
│   │
│   └── backups/                     # 项目备份
│
├── shared/                          # 跨项目共享目录
│   ├── common-libs/                 # 公共库
│   └── shared-uploads/              # 共享上传
│
└── scripts/                         # 维护脚本
    ├── backup.sh
    └── cleanup.sh
```

注：在每个目录下各有一个测试文件用于检测连接的正确性。

##### PHP

部署需要的目录：

- 配置文件目录：nginx-php/config/php/
- 网页文件目录：nginx-php/data/html
- 日志文件目录：nginx-php/logs/php/

```shell
[root@Master ~]# vim php-deployment.yaml
apiVersion: apps/v1
kind: Deployment
metadata:
  name: php-deployment
  namespace: web-apps
  labels:
    app: php-app
spec:
  replicas: 3
  selector:
    matchLabels:
      app: php-app
  template:
    metadata:
      labels:
        app: php-app
    spec:
      containers:
      - name: php
        image: myharbor:80/library/phpfpm:latest
        ports:
        - containerPort: 9000
        volumeMounts:
        - name: nfs-data
          mountPath: /usr/local/nginx/html
          subPath: nginx-php/data
        - name: nfs-data
          mountPath: /var/log/php
          subPath: nginx-php/logs/php
        - name: nfs-data
          mountPath: /etc/php-fpm.d/www.conf
          subPath: nginx-php/config/www.conf
      volumes:
      - name: nfs-data
        persistentVolumeClaim:
          claimName: pvc-web

[root@Master ~]# vim php-service.yaml
---
apiVersion: v1
kind: Service
metadata:
  name: php-service
  namespace: web-apps
spec:
  selector:
    app: php-app
  ports:
  - port: 9000
    targetPort: 9000
  type: ClusterIP
  
#部署
[root@Master ~]# kubectl apply -f php-deployment.yaml 
deployment.apps/php-deployment created
[root@Master ~]# kubectl apply -f php-service.yaml
service/php-service created

#检查
[root@Master ~]# kubectl exec -it php-deployment-5687b79c8f-7md62 -n web-apps -- /bin/bash
[root@php-deployment-5687b79c8f-7md62 /]# ls /usr/local/nginx/html/
index.php
[root@php-deployment-5687b79c8f-7md62 /]# ls /var/log/php
a-log.txt
```

#####  Nginx

部署需要以下目录：

- 配置文件目录：nginx-php/config/nginx/
- 网页文件目录：nginx-php/data/html/
- 日志文件目录：nginx-php/logs/nginx/

```
[root@Master ~]# vim nginx-php-deployment.yaml
apiVersion: apps/v1
kind: Deployment
metadata:
  name: nginx-php-deployment
  namespace: web-apps
  labels:
    app: nginx-php
spec:
  replicas: 2
  selector:
    matchLabels:
      app: nginx-php
  template:
    metadata:
      labels:
        app: nginx-php
    spec:
      containers:
      - name: nginx
        image: myharbor:80/library/nginx:latest
        ports:
        - containerPort: 80
        volumeMounts:
        - name: nfs-data
          mountPath: /usr/local/nginx/html
          subPath: nginx-php/data
        - name: nfs-data
          mountPath: /usr/local/nginx/logs
          subPath: nginx-php/logs/nginx
        - name: nfs-data
          mountPath: /usr/local/nginx/conf/nginx.conf
          subPath: nginx-php/config/nginx.conf
      volumes:
      - name: nfs-data
        persistentVolumeClaim:
          claimName: pvc-web

[root@Master ~]# vim nginx-php-service.yaml
---
apiVersion: v1
kind: Service
metadata:
  name: nginx-php-service
  namespace: web-apps
spec:
  selector:
    app: nginx-php
  ports:
  - port: 80
    targetPort: 80
  type: ClusterIP
  
[root@Master ~]# kubectl apply -f nginx-php-deployment.yaml
[root@Master ~]# kubectl apply -f nginx-php-service.yaml
```

确定服务的ClusterIP

```
[root@Master ~]# kubectl get service -n web-apps -o wide
NAME            TYPE        CLUSTER-IP      EXTERNAL-IP   PORT(S)    AGE     SELECTOR
nginx-php-service   ClusterIP   10.108.7.240    <none>        80/TCP     9m      app=nginx-php
php-service     ClusterIP   10.104.26.208   <none>        9000/TCP   9m24s   app=php-app
```

在NFS服务器配置服务：

```shell
[root@NFS nginx-php]# vim data/index.php 
#测试页面自拟
[root@NFS nginx-php]# vim config/nginx.conf
location ~ \.php$ {
            root           html;
            fastcgi_pass   php-service:9000;
            fastcgi_index  index.php;
       #这里也取消注释，我们需要像php传递一些参数
            fastcgi_param  NGINX_HOSTNAME $hostname;
            include        fastcgi.conf;
        }
        
[root@NFS nginx-php]# vim config/www.conf
...
listen = 0.0.0.0:9000
...
;listen.allowed_clients = 127.0.0.1
....
```

##### 滚动在重新加载配置时的用处

当修改了NFS中相应服务配置文件后，想要pod重新加载而又不影响服务，就可以利用滚动来进行滚动重启（比直接删除 Pod 更优雅，多副本时无服务中断）。

```shell
[root@Master ~]# kubectl rollout restart deployment -n web-apps nginx-php-deployment
```

##### 验证服务的负载均衡

```shell
[root@Master ~]# curl 10.108.7.240/index.php
✅ Nginx + PHP-FPM 连接成功！
PHP 版本：5.4.16
当前时间：2026-01-24 09:55:55
📌 PHP容器主机名：php-deployment-864d9f67ff-zjdbb
📌 Nginx容器主机名：nginx-php-deployment-6cbd947dcf-bsjvx
[root@Master ~]# curl 10.108.7.240/index.php
✅ Nginx + PHP-FPM 连接成功！
PHP 版本：5.4.16
当前时间：2026-01-24 09:55:57
📌 PHP容器主机名：php-deployment-864d9f67ff-nqjk8
📌 Nginx容器主机名：nginx-php-deployment-6cbd947dcf-bbc4t
[root@Master ~]# curl 10.108.7.240/index.php
✅ Nginx + PHP-FPM 连接成功！
PHP 版本：5.4.16
当前时间：2026-01-24 09:56:04
📌 PHP容器主机名：php-deployment-864d9f67ff-h7b9r
📌 Nginx容器主机名：nginx-php-deployment-6cbd947dcf-bbc4t
[root@Master ~]# curl 10.108.7.240/index.php
✅ Nginx + PHP-FPM 连接成功！
PHP 版本：5.4.16
当前时间：2026-01-24 09:56:08
📌 PHP容器主机名：php-deployment-864d9f67ff-zjdbb
📌 Nginx容器主机名：nginx-php-deployment-6cbd947dcf-bbc4t
[root@Master ~]# curl 10.108.7.240/index.php
✅ Nginx + PHP-FPM 连接成功！
PHP 版本：5.4.16
当前时间：2026-01-24 09:56:09
📌 PHP容器主机名：php-deployment-864d9f67ff-nqjk8
📌 Nginx容器主机名：nginx-php-deployment-6cbd947dcf-bsjvx
```

#### Tomcat+nginx的Deployment管理

Java11 , Tomcat 9.0.115，NFS目录结构参考nginx+php

```shell
[root@NFS web]# chown -R nobody:nobody /nfs_share/web
[root@NFS web]# chmod -R 755 /nfs_share/web/
```

##### Tomcat

```shell
[root@Master ~]# vim tomcat-deployment.yaml
apiVersion: apps/v1
kind: Deployment
metadata:
  name: tomcat-deployment
  namespace: web-apps
  labels:
    app: tomcat-app
spec:
  replicas: 3
  selector:
    matchLabels:
      app: tomcat-app
  template:
    metadata:
      labels:
        app: tomcat-app
    spec:
      containers:
      - name: tomcat
        image: myharbor:80/library/tomcat:latest
        imagePullPolicy: IfNotPresent
        ports:
        - containerPort: 8080
        env:
        - name: CATALINA_OPTS
          value: "-Djava.awt.headless=true"
        volumeMounts:
        - name: nfs-data
          mountPath: /usr/local/tomcat/webapps
          subPath: tomcat-nginx/data
        - name: nfs-data
          mountPath: /usr/local/tomcat/conf
          subPath: tomcat-nginx/config/tomcat
        - name: nfs-data
          mountPath: /usr/local/tomcat/logs
          subPath: tomcat-nginx/logs/tomcat
      volumes:
      - name: nfs-data
        persistentVolumeClaim:
          claimName: pvc-web
          
          
[root@Master ~]# vim tomcat-service.yaml
---
apiVersion: v1
kind: Service
metadata:
  name: tomcat-service
  namespace: web-apps
spec:
  selector:
    app: tomcat-app
  ports:
  - port: 8080
    targetPort: 8080
  type: ClusterIP
  

[root@Master ~]# kubectl apply -f tomcat-deployment.yaml
[root@Master ~]# kubectl apply -f tomcat-service.yaml
```

##### Nginx

反向代理实现负载均衡

```shell
[root@Master ~]# vim nginx-tomcat-deployment.yaml
apiVersion: apps/v1
kind: Deployment
metadata:
  name: nginx-tomcat-deployment
  namespace: web-apps
  labels:
    app: nginx-tomcat
spec:
  replicas: 2
  selector:
    matchLabels:
      app: nginx-tomcat
  template:
    metadata:
      labels:
        app: nginx-tomcat
    spec:
      containers:
      - name: nginx
        image: myharbor:80/library/nginx:latest
        ports:
        - containerPort: 80
        volumeMounts:
        - name: nfs-data
          mountPath: /usr/local/nginx/conf/nginx.conf
          subPath: tomcat-nginx/config/nginx/nginx.conf
        - name: nfs-data
          mountPath: /usr/local/nginx/logs
          subPath: tomcat-nginx/logs/nginx
      volumes:
      - name: nfs-data
        persistentVolumeClaim:
          claimName: pvc-web
         
[root@Master ~]# vim nginx-tomcat-service.yaml
---
apiVersion: v1
kind: Service
metadata:
  name: nginx-tomcat-service
  namespace: web-apps
spec:
  selector:
    app: nginx-tomcat
  ports:
  - port: 80
    targetPort: 80
  type: ClusterIP
  
[root@Master ~]# kubectl apply -f nginx-tomcat-deployment.yaml
[root@Master ~]# kubectl apply -f nginx-tomcat-service.yaml
```

配置Nginx + 滚动更新

```shell
[root@NFS tomcat-nginx]# vim config/nginx/nginx.conf
...
http {
    include       mime.types;
    default_type  application/octet-stream;
    sendfile        on;
    keepalive_timeout  65;
    #gzip  on;
    upstream tomcat_backend {
        server tomcat-service:8080;
    }

    server {
        listen       80;
        server_name  localhost;
        location / { 
          proxy_pass http://tomcat_backend;
          proxy_set_header Host $host;
          proxy_set_header X-Real-IP $remote_addr;
          proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
          proxy_set_header X-Forwarded-Proto $scheme;
        }
        
        #
        error_page   500 502 503 504  /50x.html;
        location = /50x.html {
            root   html;
        }
    }
...

[root@Master ~]# kubectl rollout restart deployment -n web-apps nginx-tomcat-deployment
```

测试反向代理与负载均衡结果：

```shell
[root@Master ~]# curl 10.96.213.245/HostInfoApp/hostinfo
tomcat_hostname=tomcat-deployment-78464444f4-62q4h
nginx_hostname=10.244.0.0
[root@Master ~]# curl 10.96.213.245/HostInfoApp/hostinfo
tomcat_hostname=tomcat-deployment-78464444f4-vtqvz
nginx_hostname=10.244.0.0
[root@Master ~]# curl 10.96.213.245/HostInfoApp/hostinfo
tomcat_hostname=tomcat-deployment-78464444f4-7tb2k
nginx_hostname=10.244.0.0
```

#### WEB集群现状

```shell
[root@Master ~]# kubectl get service -n web-apps 
NAME                   TYPE        CLUSTER-IP      EXTERNAL-IP   PORT(S)    AGE
nginx-php-service          ClusterIP   10.108.7.240    <none>        80/TCP     24h
nginx-tomcat-service   ClusterIP   10.96.213.245   <none>        80/TCP     41m
php-service            ClusterIP   10.104.26.208   <none>        9000/TCP   24h
tomcat-service         ClusterIP   10.105.93.55    <none>        8080/TCP   111m
[root@Master ~]# kubectl get pod -n web-apps 
NAME                                       READY   STATUS    RESTARTS       AGE
nginx-php-deployment-6cbd947dcf-4vm5m      1/1     Running   2 (156m ago)   21h
nginx-php-deployment-6cbd947dcf-bbc4t      1/1     Running   2 (156m ago)   23h
nginx-tomcat-deployment-7dd5df9bc7-4vc4p   1/1     Running   0              4m55s
nginx-tomcat-deployment-7dd5df9bc7-9tmfs   1/1     Running   0              4m54s
php-deployment-864d9f67ff-h7b9r            1/1     Running   1 (21h ago)    24h
php-deployment-864d9f67ff-q44ft            1/1     Running   0              21h
php-deployment-864d9f67ff-zjdbb            1/1     Running   1 (21h ago)    24h
tomcat-deployment-5f474957d4-578sm         1/1     Running   0              49m
tomcat-deployment-5f474957d4-6546d         1/1     Running   0              49m
tomcat-deployment-5f474957d4-k6fzx         1/1     Running   0              49m
```

### 数据库接入

[Mysql](https://cdn.mysql.com//Downloads/MySQL-8.0/mysql-8.0.45-1.el9.x86_64.rpm-bundle.tar)

| 主机名   | IP             | 功能           |
| -------- | -------------- | -------------- |
| DataBase | 172.26.215.235 | 提供数据库服务 |

#### 安装配置数据库

下载安装

```shell
wget https://repo.mysql.com/yum/mysql-8.0-community/el/7/x86_64/mysql-community-server-8.0.45-1.el7.x86_64.rpm
wget https://repo.mysql.com/yum/mysql-8.0-community/el/7/x86_64/mysql-community-client-8.0.45-1.el7.x86_64.rpm
wget https://repo.mysql.com/yum/mysql-8.0-community/el/7/x86_64/mysql-community-common-8.0.45-1.el7.x86_64.rpm
wget https://repo.mysql.com/yum/mysql-8.0-community/el/7/x86_64/mysql-community-libs-8.0.45-1.el7.x86_64.rpm
wget https://repo.mysql.com/yum/mysql-8.0-community/el/7/x86_64/mysql-community-client-plugins-8.0.45-1.el7.x86_64.rpm
wget https://repo.mysql.com/yum/mysql-8.0-community/el/7/x86_64/mysql-community-icu-data-files-8.0.45-1.el7.x86_64.rpm
wget https://repo.mysql.com/yum/mysql-8.0-community/el/7/x86_64/mysql-community-libs-compat-8.0.45-1.el7.x86_64.rpm

[root@DataBase ~]# yum -y install mysql-community*.rpm
```

配置

```shell
[root@DataBase ~]# systemctl start mysqld
[root@DataBase ~]# cat /var/log/mysqld.log | grep password
[root@DataBase ~]# mysql -uroot -pbF6p*J*pljmp
mysql> alter user root@'localhost' identified by '规范密码';
mysql> quit
[root@DataBase ~]# mysql -uroot -p密码
mysql> create database web;
mysql> use web;
mysql> create table user(id int primary key auto_increment,name varchar(20),passwd char(64));
mysql> show tables;
+---------------+
| Tables_in_web |
+---------------+
| user          |
+---------------+
1 row in set (0.00 sec)
mysql> INSERT INTO user (name, passwd) VALUES ('admin', SHA2('admin123', 256));
mysql> select * from user;
+----+-------+------------------------------------------------------------------+
| id | name  | passwd                                                           |
+----+-------+------------------------------------------------------------------+
|  1 | admin | 240be518fabd2724ddb6f04eeb1da5967448d7e831c08c8fa822809f74c720a9 |
+----+-------+------------------------------------------------------------------+
1 row in set (0.00 sec)
```

创建连接用户

```mysql
mysql> create user 'web-connector'@'%' identified by '密码';
mysql> grant all privileges on web.* to 'web-connector'@'%';
```

#### 接入Kubernetes集群

Service+Endpoints接入外部服务器

```shell
[root@Master ~]# vim external-db-service.yaml
---
apiVersion: v1
kind: Service
metadata:
  name: mysql-external
  namespace: web-apps
spec:
  ports:
  - port: 3306
    targetPort: 3306
  type: ClusterIP
---
apiVersion: v1
kind: Endpoints
metadata:
  name: mysql-external
  namespace: web-apps
subsets:
  - addresses:
    - ip: 172.26.215.235  
    ports:
    - port: 3306
    
[root@Master ~]# kubectl apply -f external-db-service.yaml
```

检查测试

```shell
[root@Master ~]# kubectl get service -n web-apps 
NAME                   TYPE        CLUSTER-IP      EXTERNAL-IP   PORT(S)    AGE
mysql-external         ClusterIP   10.98.254.115   <none>        3306/TCP   11s
...
[root@Master ~]# kubectl get endpoints -n web-apps 
NAME                   ENDPOINTS                                            AGE
mysql-external         172.26.215.235:3306                                  23s
...

#准备测试镜像
[root@Harbor download]# docker pull mysql:8.0
[root@Harbor download]# docker tag docker.io/library/mysql:8.0 myharbor:80/library/mysql:8.0
[root@Harbor download]# docker push myharbor:80/library/mysql:8.0

#测试
kubectl run mysql-test -n web-apps \
  --image=myharbor:80/library/mysql:8.0 \
  --rm -it \
  --restart=Never \
  -- bash
bash-5.1# mysql -h mysql-external -P 3306 -uweb-connector -p
Enter password:
mysql> show databases;
+--------------------+
| Database           |
+--------------------+
| information_schema |
| performance_schema |
| web                |
+--------------------+
3 rows in set (0.00 sec)
mysql> select * from web.user;
+----+-------+------------------------------------------------------------------+
| id | name  | passwd                                                           |
+----+-------+------------------------------------------------------------------+
|  1 | admin | 240be518fabd2724ddb6f04eeb1da5967448d7e831c08c8fa822809f74c720a9 |
+----+-------+------------------------------------------------------------------+
1 row in set (0.00 sec)
```

### 对外发布服务

拉取镜像

```shell
[root@Harbor download]# docker pull swr.cn-north-4.myhuaweicloud.com/ddn-k8s/registry.k8s.io/ingress-nginx/controller:v1.10.0
[root@Harbor download]# docker tag swr.cn-north-4.myhuaweicloud.com/ddn-k8s/registry.k8s.io/ingress-nginx/controller:v1.10.0 myharbor:80/library/ingress-nginx-controller:v1.10.0
[root@Harbor download]# docker push myharbor:80/library/ingress-nginx-controller:v1.10.0

[root@Harbor download]# docker pull swr.cn-north-4.myhuaweicloud.com/ddn-k8s/registry.k8s.io/ingress-nginx/kube-webhook-certgen:v1.4.0
[root@Harbor download]# docker tag swr.cn-north-4.myhuaweicloud.com/ddn-k8s/registry.k8s.io/ingress-nginx/kube-webhook-certgen:v1.4.0 myharbor:80/library/kube-webhook-certgen:v1.4.0
[root@Harbor download]# docker push myharbor:80/library/kube-webhook-certgen:v1.4.0
```

#### [ingress-nginx](https://github.com/kubernetes/ingress-nginx/releases/download/helm-chart-4.10.0/ingress-nginx-4.10.0.tgz)

```shell
#部署ingress
[root@Master ~]# kubectl create namespace ingress-nginx
[root@Master ~]# kubectl apply -f ingress-nginx.yaml
[root@Master ~]# kubectl get pod -n ingress-nginx 
NAME                                        READY   STATUS      RESTARTS   AGE
ingress-nginx-admission-create-2qf68        0/1     Completed   0          29s
ingress-nginx-admission-patch-65wlc         0/1     Completed   2          29s
ingress-nginx-controller-7bd8dc5f87-4c7mf   1/1     Running     0          29s
```

#### 修改Ingress-nginx-controller配置

```shell
[root@Master ~]# kubectl patch svc ingress-nginx-controller -n ingress-nginx -p '{"spec":{"externalTrafficPolicy":"Cluster"}}'
```

#### 创建路由规则

```shell
[root@Master ~]# vim ingress-rule-web.yaml
---
apiVersion: networking.k8s.io/v1
kind: Ingress
metadata:
  name: web-ingress
  namespace: web-apps
  annotations:
    nginx.ingress.kubernetes.io/rewrite-target: /$2
    nginx.ingress.kubernetes.io/use-regex: "true"
spec:
  ingressClassName: nginx
  rules:
  - host: jasmine.com
    http:
      paths:
      - path: /php(/|$)(.*) 
        pathType: Prefix
        backend:
          service:
            name: nginx-php-service
            port:
              number: 80
      - path: /tomcat(/|$)(.*)
        pathType: Prefix
        backend:
          service:
            name: nginx-tomcat-service
            port:
              number: 80
      
              
[root@Master ~]# kubectl apply -f ingress-rule-web.yaml 
[root@Master ~]# kubectl get ingress -n web-apps 
NAME          CLASS   HOSTS         ADDRESS   PORTS   AGE
web-ingress   nginx   jasmine.com             80      38s
[root@Master ~]# kubectl get svc -n ingress-nginx ingress-nginx-controller
NAME                       TYPE           CLUSTER-IP   EXTERNAL-IP   PORT(S)                      AGE
ingress-nginx-controller   LoadBalancer   10.99.7.17   <pending>     80:31441/TCP,443:31282/TCP   11m
```

测试

```shell
[root@Master ~]# curl -H "Host: jasmine.com" http://10.99.7.17/php/index.php
✅ Nginx + PHP-FPM 连接成功！
PHP 版本：5.4.16
当前时间：2026-01-26 12:28:26
📌 PHP容器主机名：php-deployment-864d9f67ff-zjdbb
📌 Nginx容器主机名：nginx-php-deployment-6cbd947dcf-bbc4t
[root@Master ~]# curl http://jasmine.com/php/
^C
[root@Master ~]# curl -H "Host: jasmine.com" http://10.99.7.17/tomcat/HostInfoApp/hostinfo
tomcat_hostname=tomcat-deployment-78464444f4-vtqvz
nginx_hostname=10.244.0.0
[root@Master ~]# curl -H "Host: jasmine.com" http://10.99.7.17/tomcat/HostInfoApp/hostinfo
tomcat_hostname=tomcat-deployment-78464444f4-62q4h
nginx_hostname=10.244.0.0
[root@Master ~]# curl -H "Host: jasmine.com" http://10.99.7.17/tomcat/HostInfoApp/hostinfo
tomcat_hostname=tomcat-deployment-78464444f4-vtqvz
nginx_hostname=10.244.0.0
[root@Master ~]# curl -H "Host: jasmine.com" http://10.99.7.17/tomcat/HostInfoApp/hostinfo
tomcat_hostname=tomcat-deployment-78464444f4-7tb2k
nginx_hostname=10.244.0.0
```

#### 边缘节点发布服务

创建代理主机A作为边缘节点进行服务的发布，所有的安全措施在A上实现：

| 主机名    | IP             | 功能               |
| --------- | -------------- | ------------------ |
| Edge-Node | 172.26.215.236 | 代理互联网访问请求 |

```shell
[root@Edge-Node nginx-1.24.0]# yum -y install gcc make openssl-devel pcre-devel
#源码编译安装nginx略
```

配置流量代理

```shell
[root@Edge-Node nginx]# vim conf/nginx.conf
...
upstream k8s_backend {
        server 172.26.215.231:31441;
        keepalive 32;
     }
    server {
        listen       80;
        server_name  jasmine.com;
        location / {
          proxy_pass http://k8s_backend;
          proxy_set_header Host jasmine.com;	#设置访问头
          proxy_set_header Accept-Encoding "";	#接收网页编码
          proxy_set_header X-Real-IP $remote_addr;
          proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
        }
...

#服务
cat > /etc/systemd/system/nginx.service << 'EOF'
[Unit]
Description=The nginx HTTP and reverse proxy server
After=network.target remote-fs.target nss-lookup.target

[Service]
Type=forking
# 根据你的实际安装路径配置
PIDFile=/usr/local/nginx/logs/nginx.pid
ExecStartPre=/usr/local/nginx/sbin/nginx -t
ExecStart=/usr/local/nginx/sbin/nginx
ExecReload=/bin/kill -s HUP $MAINPID
ExecStop=/bin/kill -s QUIT $MAINPID
PrivateTmp=true

[Install]
WantedBy=multi-user.target
EOF

[root@Edge-Node nginx]# systemctl enable --now nginx.service
```

测试

```shell
[root@Edge-Node nginx]# curl http://localhost/php/index.php
✅ Nginx + PHP-FPM 连接成功！
PHP 版本：5.4.16
当前时间：2026-01-27 08:06:25
📌 PHP容器主机名：php-deployment-864d9f67ff-5pdd9
📌 Nginx容器主机名：nginx-php-deployment-6cbd947dcf-drbmv
[root@Edge-Node nginx]# curl http://localhost/tomcat/HostInfoApp/hostinfo
tomcat_hostname=tomcat-deployment-78464444f4-vtqvz
nginx_hostname=172.26.215.231
```

浏览器访问公网：

nginx+php

![image-20260127161704085](./Web%E9%9B%86%E7%BE%A4%E9%A1%B9%E7%9B%AE.assets/image-20260127161704085.png)

tomcat+nginx

![image-20260127161952564](./Web%E9%9B%86%E7%BE%A4%E9%A1%B9%E7%9B%AE.assets/image-20260127161952564.png)

### ELK日志分析

| 主机名  | IP             | 功能    |
| ------- | -------------- | ------- |
| worker4 | 172.26.215.237 | ELK节点 |
| worker5 | 172.26.215.237 | ELK节点 |
| worker6 | 172.26.215.237 | ELK节点 |

获取镜像

```shell
[root@Harbor ~]# docker pull swr.cn-north-4.myhuaweicloud.com/ddn-k8s/docker.io/library/elasticsearch:7.14.0
[root@Harbor ~]# docker tag swr.cn-north-4.myhuaweicloud.com/ddn-k8s/docker.io/library/elasticsearch:7.14.0 myharbor:80/library/elasticsearch:7.14.0
[root@Harbor ~]# docker push myharbor:80/library/elasticsearch:7.14.0

[root@Harbor ~]# docker pull swr.cn-north-4.myhuaweicloud.com/ddn-k8s/docker.io/library/logstash:7.14.0
[root@Harbor ~]# docker tag swr.cn-north-4.myhuaweicloud.com/ddn-k8s/docker.io/library/logstash:7.14.0 myharbor:80/library/logstash:7.14.0
[root@Harbor ~]# docker push myharbor:80/library/logstash:7.14.0

[root@Harbor ~]# docker pull swr.cn-north-4.myhuaweicloud.com/ddn-k8s/docker.io/library/kibana:7.14.0
[root@Harbor ~]# docker tag swr.cn-north-4.myhuaweicloud.com/ddn-k8s/docker.io/library/kibana:7.14.0 myharbor:80/library/kibana:7.14.0
[root@Harbor ~]# docker push myharbor:80/library/kibana:7.14.0
```

NFS目录结构

```text
/nfs_share/web/elk/
ela/es-0 es-1 es-2
logstash/
kibana
```

#### 创建PV和PVC

定义存储类型

```
[root@Master ~]# vim ela-storageclass.yaml
apiVersion: storage.k8s.io/v1
kind: StorageClass
metadata:
  name: es-pv
provisioner: kubernetes.io/no-provisioner
volumeBindingMode: WaitForFirstConsumer
allowVolumeExpansion: true

[root@Master ~]# kubectl apply -f ela-storageclass.yaml
```

##### elasticsearch

```shell
[root@Master ~]# vim ela-pv.yaml
---
apiVersion: v1
kind: PersistentVolume
metadata:
  name: elasticsearch-pv-0
  labels:
    type: nfs
    app: elasticsearch
spec:
  storageClassName: es-pv
  capacity:
    storage: 40Gi
  volumeMode: Filesystem
  accessModes:
    - ReadWriteMany  
  persistentVolumeReclaimPolicy: Retain
  mountOptions:
    - hard
    - nfsvers=4.1
    - noatime
    - nodiratime
  nfs:
    server: 172.26.215.230
    path: /nfs_share/web/elk/ela/es-0
---
apiVersion: v1
kind: PersistentVolume
metadata:
  name: elasticsearch-pv-1
  labels:
    type: nfs
    app: elasticsearch
spec:
  storageClassName: es-pv
  capacity:
    storage: 40Gi
  volumeMode: Filesystem
  accessModes:
    - ReadWriteMany  
  persistentVolumeReclaimPolicy: Retain
  mountOptions:
    - hard
    - nfsvers=4.1
    - noatime
    - nodiratime
  nfs:
    server: 172.26.215.230
    path: /nfs_share/web/elk/ela/es-1
---
apiVersion: v1
kind: PersistentVolume
metadata:
  name: elasticsearch-pv-2
  labels:
    type: nfs
    app: elasticsearch
spec:
  storageClassName: es-pv
  capacity:
    storage: 40Gi
  volumeMode: Filesystem
  accessModes:
    - ReadWriteMany 
  persistentVolumeReclaimPolicy: Retain
  mountOptions:
    - hard
    - nfsvers=4.1
    - noatime
    - nodiratime
  nfs:
    server: 172.26.215.230
    path: /nfs_share/web/elk/ela/es-2 
    
[root@Master ~]# kubectl apply -f ela-pv.yaml

#此处PVC可以通过StatefulSet 自动创建。
```

##### logstash + kibana

```shell
[root@Master ~]# vim lg-kb-pv.yaml
---
apiVersion: v1
kind: PersistentVolume
metadata:
  name: logstash-kibana-pv
  labels:
    type: nfs
    app: logstash-kibana
spec:
  capacity:
    storage: 40Gi
  volumeMode: Filesystem
  accessModes:
    - ReadWriteMany 
  persistentVolumeReclaimPolicy: Retain
  mountOptions:
    - hard
    - nfsvers=4.2
    - noac
    - sync
    - actimeo=5
  nfs:
    server: 172.26.215.230
    path: /nfs_share/web/elk/

[root@Master ~]# vim lg-kb-pvc.yaml
---
kind: PersistentVolumeClaim
apiVersion: v1
metadata:
  name: pvc-lg-kb
  namespace: web-apps
spec:
  volumeMode: Filesystem		
  accessModes:					
    - ReadWriteMany
  resources:				
    requests:
      storage: 5Gi
  selector:
    matchLabels:
      app: logstash-kibana
      
[root@Master ~]# kubectl apply -f lg-kb-pv.yaml
[root@Master ~]# kubectl apply -f lg-kb-pvc.yaml
```

加入k8s集群并打上标签

```shell
[root@Master ~]# kubectl label nodes worker4 elk-node=true
[root@Master ~]# kubectl label nodes worker5 elk-node=true
[root@Master ~]# kubectl label nodes worker6 elk-node=true
```

#### Elasticsearch

```shell
[root@Master ~]# vim elasticsearch.yaml
apiVersion: apps/v1
kind: StatefulSet  
metadata:
  name: elasticsearch
  namespace: web-apps
spec:
  serviceName: elasticsearch  
  replicas: 3
  selector:
    matchLabels:
      app: elasticsearch
  template:
    metadata:
      labels:
        app: elasticsearch
    spec:
      nodeSelector:
        elk-node: "true"
      containers:
      - name: elasticsearch
        image: myharbor:80/library/elasticsearch:7.14.0
        env:
        - name: cluster.name
          value: "web-apps-es-cluster"
        - name: node.name
          valueFrom:
            fieldRef:
              fieldPath: metadata.name
        - name: ES_JAVA_OPTS  # Elasticsearch 内存设置
          value: "-Xms512m -Xmx512m"
        - name: discovery.seed_hosts
          value: "elasticsearch-0.elasticsearch.web-apps.svc.cluster.local:9300,elasticsearch-1.elasticsearch.web-apps.svc.cluster.local:9300,elasticsearch-2.elasticsearch.web-apps.svc.cluster.local:9300"
        - name: cluster.initial_master_nodes
          value: "elasticsearch-0,elasticsearch-1,elasticsearch-2"
        - name: bootstrap.memory_lock  # 锁定内存，提高性能
          value: "false"
        - name: network.host
          value: "0.0.0.0"
        - name: http.port
          value: "9200"
        - name: http.cors.enabled
          value: "true"
        - name: node.roles  
          value: "master,data,ingest"
        
        ports:
        - containerPort: 9200
          name: http
        - containerPort: 9300
          name: transport
        volumeMounts:
        - name: data
          mountPath: /usr/share/elasticsearch/data
        securityContext:  # 添加安全上下文
          privileged: false
          capabilities:
            add:
              - IPC_LOCK
          runAsUser: 1000  # Elasticsearch 默认用户
        readinessProbe:  # 添加健康检查
          tcpSocket:
            port: 9200
          initialDelaySeconds: 30
          periodSeconds: 10
        livenessProbe:
          tcpSocket:
            port: 9200
          initialDelaySeconds: 30
          periodSeconds: 30
  volumeClaimTemplates:
  - metadata:
      name: data
    spec:
      accessModes: ["ReadWriteMany"]
      storageClassName: "es-pv"
      resources:
        requests:
          storage: 40Gi
---
apiVersion: v1
kind: Service
metadata:
  name: elasticsearch
  namespace: web-apps
spec:
  clusterIP: None  # Headless Service，用于 StatefulSet DNS 解析
  selector:
    app: elasticsearch
  ports:
  - port: 9200
    name: http
    targetPort: 9200
  - port: 9300
    name: transport
    targetPort: 9300
    
[root@Master ~]# kubectl apply -f elasticsearch.yaml
```

测试：

```shell
[root@Master ~]# kubectl get pod -n web-apps
NAME                                       READY   STATUS    RESTARTS      AGE
elasticsearch-0                            1/1     Running   0             10m
elasticsearch-1                            1/1     Running   0             9m20s
elasticsearch-2                            1/1     Running   0             8m32
[root@Master ~]# kubectl exec -it elasticsearch-0 -n web-apps -- curl -s "localhost:9200/"
```

#### Logstash

```
[root@Master ~]# vim logstash.yaml
apiVersion: apps/v1
kind: Deployment
metadata:
  name: logstash
  namespace: web-apps
spec:
  replicas: 1
  selector:
    matchLabels:
      app: logstash
  template:
    metadata:
      labels:
        app: logstash
    spec:
      nodeSelector:
        elk-node: "true"
      containers:
      - name: logstash
        image: myharbor:80/library/logstash:7.14.0
        command: ["/usr/share/logstash/bin/logstash"]
        args:
          - "--path.settings=/usr/share/logstash/config"
          - "--config.reload.automatic"
        volumeMounts:
        - name: config
          mountPath: /usr/share/logstash/config/logstash.yml
          subPath: logstash/config/logstash.yml
        - name: config
          mountPath: /usr/share/logstash/pipeline/nginx.conf
          subPath: logstash/config/nginx.conf
        - name: config
          mountPath: /usr/share/logstash/pipeline/tomcat.conf
          subPath: logstash/config/tomcat.conf
        - name: config
          mountPath: /usr/share/logstash/config/pipelines.yml
          subPath: logstash/config/pipelines.yml
        - name: logs
          mountPath: /mnt/logs
      volumes:
      - name: config
        persistentVolumeClaim:
          claimName: pvc-lg-kb
      - name: logs
        persistentVolumeClaim:
          claimName: pvc-web
---
apiVersion: v1
kind: Service
metadata:
  name: logstash
  namespace: web-apps
spec:
  type: NodePort
  selector:
    app: logstash
  ports:
  - port: 5044
    targetPort: 5044
    name: beats
  - port: 9600
    targetPort: 9600
    name: http
    
[root@Master ~]# kubectl apply -f logstash.yaml
```

#### Kibana

确定集群域名：

```
[root@Master ~]# cat /var/lib/kubelet/config.yaml | grep -i -C2 clusterdns
    cacheUnauthorizedTTL: 0s
cgroupDriver: systemd
clusterDNS:
- 10.96.0.10
clusterDomain: cluster.local
```

Deployment部署：

```shell
[root@Master ~]# vim kibana.yaml
apiVersion: apps/v1
kind: Deployment
metadata:
  name: kibana
  namespace: web-apps
spec:
  replicas: 1
  selector:
    matchLabels:
      app: kibana
  template:
    metadata:
      labels:
        app: kibana
    spec:
      nodeSelector:
        elk-node: "true"
      containers:
      - name: kibana
        image: myharbor:80/library/kibana:7.14.0
        ports:
        - containerPort: 5601
        env:
        - name: ELASTICSEARCH_HOSTS
          value: "http://elasticsearch.web-apps.svc.cluster.local:9200"
        - name: SERVER_BASEPATH		#不用根目录更加安全
          value: "/_kibana"
        - name: SERVER_REWRITEBASEPATH
          value: "true"
        volumeMounts:
        - name: config
          mountPath: /usr/share/kibana/config/kibana.yml
          subPath: kibana/config/kibana.yml  
      volumes:
      - name: config
        persistentVolumeClaim:
          claimName: pvc-lg-kb
---
apiVersion: v1
kind: Service
metadata:
  name: kibana
  namespace: web-apps    
spec:
  type: NodePort
  selector:
    app: kibana
  ports:
  - port: 80			#供ingress发布服务
    targetPort: 5601
    nodePort: 30001
    
[root@Master ~]# kubectl apply -f kibana.yaml
```

##### 对外发布kibana

路由规则配置

```shell
[root@Master ~]# vim ingress-rule-kibana.yaml
---
apiVersion: networking.k8s.io/v1
kind: Ingress
metadata:
  name: kibana-ingress
  namespace: web-apps
  annotations:
    nginx.ingress.kubernetes.io/proxy-body-size: "0"
    inginx.ingress.kubernetes.io/rewrite-target: /$2
spec:
  ingressClassName: nginx
  rules:
  - host: kibana.jasmine.com
    http:
      paths:
      - path: /_kibana
        pathType: Prefix
        backend:
          service:
            name: kibana
            port:
              number: 5601
           
[root@Master ~]# kubectl apply -f ingress-rule-kibana.yaml
```

调整边缘节点的代理规则

```shell
[root@Edge-Node ~]# vim /usr/local/nginx/conf/nginx.conf
...
     server {
        .....    #加入：
        
        location /_kibana {
            proxy_pass http://k8s_backend;
            proxy_set_header Host kibana.jasmine.com;
            proxy_set_header Accept-Encoding "";
            proxy_set_header X-Real-IP $remote_addr;
            proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
            proxy_set_header X-Forwarded-Proto $scheme;
            proxy_set_header X-Forwarded-Host $host;
            proxy_set_header X-Forwarded-Port $server_port;
            
            proxy_connect_timeout 300;
            proxy_send_timeout 300;
            proxy_read_timeout 300;
            send_timeout 300;
            
            proxy_http_version 1.1;
            proxy_set_header Upgrade $http_upgrade;
            proxy_set_header Connection "upgrade";
        }

...
[root@Edge-Node ~]# /usr/local/nginx/sbin/nginx -s reload
```

访问:

![image-20260128220242577](./Web%E9%9B%86%E7%BE%A4%E9%A1%B9%E7%9B%AE.assets/image-20260128220242577.png)

日志分析统计:

![image-20260128222236732](./Web%E9%9B%86%E7%BE%A4%E9%A1%B9%E7%9B%AE.assets/image-20260128222236732.png)

![image-20260128220201310](./Web%E9%9B%86%E7%BE%A4%E9%A1%B9%E7%9B%AE.assets/image-20260128220201310.png)

### 项目当前架构总览

```shell
[root@Master ~]# kubectl get pod -n web-apps
NAME                                       READY   STATUS    RESTARTS        AGE
elasticsearch-0                            1/1     Running   0               151m
elasticsearch-1                            1/1     Running   0               151m
elasticsearch-2                            1/1     Running   0               150m
kibana-f9f979d5-5s7xg                      1/1     Running   0               101m
logstash-cf9db546c-p8ks5                   1/1     Running   0               19m
nginx-php-deployment-76759bcdd-92gbr       1/1     Running   2 (3h34m ago)   22h
nginx-php-deployment-76759bcdd-fnz6b       1/1     Running   0               20h
nginx-tomcat-deployment-7dd5df9bc7-4vc4p   1/1     Running   4 (3h34m ago)   3d
nginx-tomcat-deployment-7dd5df9bc7-xbllc   1/1     Running   0               20h
php-deployment-6698bb67f8-mk8p5            1/1     Running   0               20h
php-deployment-6698bb67f8-wlq7v            1/1     Running   1 (20h ago)     22h
php-deployment-6698bb67f8-z6tzv            1/1     Running   1 (20h ago)     22h
tomcat-deployment-78464444f4-7tb2k         1/1     Running   2 (20h ago)     2d2h
tomcat-deployment-78464444f4-ptzlh         1/1     Running   0               20h
tomcat-deployment-78464444f4-vtqvz         1/1     Running   2 (20h ago)     2d2h
[root@Master ~]# kubectl get pv -n web-apps
NAME                 CAPACITY   ACCESS MODES   RECLAIM POLICY   STATUS   CLAIM                           STORAGECLASS   VOLUMEATTRIBUTESCLASS   REASON   AGE
elasticsearch-pv-0   40Gi       RWX            Retain           Bound    web-apps/data-elasticsearch-0   es-pv          <unset>                          169m
elasticsearch-pv-1   40Gi       RWX            Retain           Bound    web-apps/data-elasticsearch-1   es-pv          <unset>                          169m
elasticsearch-pv-2   40Gi       RWX            Retain           Bound    web-apps/data-elasticsearch-2   es-pv          <unset>                          169m
logstash-kibana-pv   40Gi       RWX            Retain           Bound    web-apps/pvc-lg-kb                             <unset>                          124m
nfs-web-pv           10Gi       RWX            Retain           Bound    web-apps/pvc-web                nfs            <unset>                          5d23h
[root@Master ~]# kubectl get pvc -n web-apps
NAME                   STATUS   VOLUME               CAPACITY   ACCESS MODES   STORAGECLASS   VOLUMEATTRIBUTESCLASS   AGE
data-elasticsearch-0   Bound    elasticsearch-pv-0   40Gi       RWX            es-pv          <unset>                 168m
data-elasticsearch-1   Bound    elasticsearch-pv-1   40Gi       RWX            es-pv          <unset>                 152m
data-elasticsearch-2   Bound    elasticsearch-pv-2   40Gi       RWX            es-pv          <unset>                 151m
pvc-lg-kb              Bound    logstash-kibana-pv   40Gi       RWX                           <unset>                 121m
pvc-web                Bound    nfs-web-pv           10Gi       RWX            nfs            <unset>                 5d23h
[root@Master ~]# kubectl get svc -n web-apps 
NAME                   TYPE        CLUSTER-IP      EXTERNAL-IP   PORT(S)                         AGE
elasticsearch          ClusterIP   None            <none>        9200/TCP,9300/TCP               6h56m
kibana                 NodePort    10.103.63.120   <none>        80:30001/TCP                    5h15m
logstash               NodePort    10.106.33.61    <none>        5044:30930/TCP,9600:32638/TCP   4h44m
mysql-external         ClusterIP   10.98.254.115   <none>        3306/TCP                        2d5h
nginx-php-service      ClusterIP   10.97.92.125    <none>        80/TCP                          2d4h
nginx-tomcat-service   ClusterIP   10.96.213.245   <none>        80/TCP                          3d5h
php-service            ClusterIP   10.104.26.208   <none>        9000/TCP                        4d5h
tomcat-service         ClusterIP   10.105.93.55    <none>        8080/TCP                        3d6h
```

### 并发测试

```
[root@Master ~]# ab -n 10000 -c 100 http://47.109.203.127/tomcat/HostInfoApp/hostinfo
This is ApacheBench, Version 2.3 <$Revision: 1430300 $>
Copyright 1996 Adam Twiss, Zeus Technology Ltd, http://www.zeustech.net/
Licensed to The Apache Software Foundation, http://www.apache.org/

Benchmarking 47.109.203.127 (be patient)
Completed 1000 requests
Completed 2000 requests
Completed 3000 requests
Completed 4000 requests
Completed 5000 requests
Completed 6000 requests
Completed 7000 requests
Completed 8000 requests
Completed 9000 requests
Completed 10000 requests
Finished 10000 requests


Server Software:        nginx/1.24.0
Server Hostname:        47.109.203.127
Server Port:            80

Document Path:          /tomcat/HostInfoApp/hostinfo
Document Length:        81 bytes

Concurrency Level:      100
Time taken for tests:   13.115 seconds
Complete requests:      10000
Failed requests:        0
Write errors:           0
Total transferred:      2360000 bytes
HTML transferred:       810000 bytes
Requests per second:    762.47 [#/sec] (mean)
Time per request:       131.152 [ms] (mean)
Time per request:       1.312 [ms] (mean, across all concurrent requests)
Transfer rate:          175.73 [Kbytes/sec] received

Connection Times (ms)
              min  mean[+/-sd] median   max
Connect:        0    0   0.3      0      17
Processing:     5  130  52.2    132     460
Waiting:        3  130  52.2    132     460
Total:          5  130  52.2    132     461

Percentage of the requests served within a certain time (ms)
  50%    132
  66%    169
  75%    177
  80%    182
  90%    193
  95%    202
  98%    214
  99%    221
 100%    461 (longest request)
[root@Master ~]# ab -n 10000 -c 100 http://47.109.203.127/php/index.php
This is ApacheBench, Version 2.3 <$Revision: 1430300 $>
Copyright 1996 Adam Twiss, Zeus Technology Ltd, http://www.zeustech.net/
Licensed to The Apache Software Foundation, http://www.apache.org/

Benchmarking 47.109.203.127 (be patient)
Completed 1000 requests
Completed 2000 requests
Completed 3000 requests
Completed 4000 requests
Completed 5000 requests
Completed 6000 requests
Completed 7000 requests
Completed 8000 requests
Completed 9000 requests
Completed 10000 requests
Finished 10000 requests


Server Software:        nginx/1.24.0
Server Hostname:        47.109.203.127
Server Port:            80

Document Path:          /php/index.php
Document Length:        214 bytes

Concurrency Level:      100
Time taken for tests:   13.295 seconds
Complete requests:      10000
Failed requests:        0
Write errors:           0
Total transferred:      3770000 bytes
HTML transferred:       2140000 bytes
Requests per second:    752.15 [#/sec] (mean)
Time per request:       132.953 [ms] (mean)
Time per request:       1.330 [ms] (mean, across all concurrent requests)
Transfer rate:          276.91 [Kbytes/sec] received

Connection Times (ms)
              min  mean[+/-sd] median   max
Connect:        0    0   0.2      0      13
Processing:     5  132  47.7    126     780
Waiting:        3  132  47.7    126     780
Total:          5  132  47.7    127     780

Percentage of the requests served within a certain time (ms)
  50%    127
  66%    142
  75%    150
  80%    155
  90%    171
  95%    192
  98%    210
  99%    231
 100%    780 (longest request)
 
[root@Master ~]# ab -n 10000 -c 400 http://47.109.203.127/php/index.php
This is ApacheBench, Version 2.3 <$Revision: 1430300 $>
Copyright 1996 Adam Twiss, Zeus Technology Ltd, http://www.zeustech.net/
Licensed to The Apache Software Foundation, http://www.apache.org/

Benchmarking 47.109.203.127 (be patient)
Completed 1000 requests
Completed 2000 requests
Completed 3000 requests
Completed 4000 requests
Completed 5000 requests
Completed 6000 requests
Completed 7000 requests
Completed 8000 requests
Completed 9000 requests
Completed 10000 requests
Finished 10000 requests


Server Software:        nginx/1.24.0
Server Hostname:        47.109.203.127
Server Port:            80

Document Path:          /php/index.php
Document Length:        214 bytes

Concurrency Level:      400
Time taken for tests:   13.027 seconds
Complete requests:      10000
Failed requests:        0
Write errors:           0
Total transferred:      3770000 bytes
HTML transferred:       2140000 bytes
Requests per second:    767.62 [#/sec] (mean)
Time per request:       521.090 [ms] (mean)
Time per request:       1.303 [ms] (mean, across all concurrent requests)
Transfer rate:          282.61 [Kbytes/sec] received

Connection Times (ms)
              min  mean[+/-sd] median   max
Connect:        0    1   2.7      0      17
Processing:    15  509 1353.2    307   12984
Waiting:        3  509 1353.2    307   12984
Total:         15  510 1354.4    307   12999

Percentage of the requests served within a certain time (ms)
  50%    307
  66%    362
  75%    388
  80%    405
  90%    435
  95%    455
  98%   4939
  99%   9470
 100%  12999 (longest request)
```

评估：

#### **QPS对比**

- Tomcat: **762.47** 请求/秒 ⭐ **稍优**
- PHP: **752.15** 请求/秒
- 差距: 约1.4% (Tomcat略快)

#### **响应时间分析**

**Tomcat应用响应时间分布：**

- 平均响应时间: **130ms**
- 50%请求: ≤132ms
- 90%请求: ≤193ms
- 最长响应: 461ms
- **标准差: 52.2ms** (波动相对较小)

**PHP应用响应时间分布：**

- 平均响应时间: **132ms**
- 50%请求: ≤127ms (中位数稍好)
- 90%请求: ≤171ms (90分位稍好)
- 最长响应: **780ms** ⚠️ (明显偏长)
- **标准差: 47.7ms** (波动相对稳定)

#### **正面表现：**

1. **稳定性良好**：两个应用都实现了0失败率
2. **并发处理能力**：均能稳定处理100并发
3. **吞吐量适中**：QPS约750+，适合中等负载场景
4. **响应时间合理**：平均130ms左右，用户体验可接受

| 维度         | 评分 (1-5) | 说明                         |
| :----------- | :--------- | :--------------------------- |
| **吞吐能力** | 4          | QPS约750，中等负载下表现良好 |
| **响应时间** | 4          | 平均130ms，用户体验可接受    |
| **稳定性**   | 5          | 0失败率，稳定性优秀          |
