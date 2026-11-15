FROM maven:3.9-eclipse-temurin-25 AS build
WORKDIR /src
COPY java /src/java
RUN cd /src/java && mvn -q -DskipTests -pl cero-http,cero-core -am install
COPY benchmarks/docker/apps/cero/app /src/app
RUN VERSION=$(mvn -q -f /src/java/pom.xml help:evaluate -Dexpression=project.version -DforceStdout) \
    && cd /src/app && mvn -q -DskipTests -Dcero.version="$VERSION" package

FROM eclipse-temurin:25-jre
COPY --from=build /src/app/target/app.jar /app.jar
EXPOSE 8080
ENTRYPOINT ["java","-jar","/app.jar"]
